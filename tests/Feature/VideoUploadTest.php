<?php

use App\Enums\VideoLanguage;
use App\Enums\VideoStatus;
use App\Jobs\TranscodeVideo;
use App\Models\Course;
use App\Models\Lesson;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\User;
use App\Models\Video;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;

beforeEach(function () {
    Storage::fake('s3');
    Storage::fake('s3_signing')->buildTemporaryUploadUrlsUsing(
        fn (string $path) => ['url' => "https://s3.test/app/{$path}?X-Amz-Signature=fake", 'headers' => []],
    );

    $this->organization = Organization::factory()->create();
    // Every request works in the organisation the user picked (ResolveCurrentOrganization).
    $this->withSession(['current_organization_id' => $this->organization->id]);
    $this->teacher = User::factory()->create();
    Membership::factory()->teacher()->for($this->organization)->for($this->teacher)->create();

    $course = Course::factory()->for($this->organization)->create(['owner_id' => $this->teacher->id]);
    $this->lesson = Lesson::factory()->for($course)->create();
});

function requestUploadUrl(Lesson $lesson, array $data = []): TestResponse
{
    return test()->postJson(route('lessons.video.upload-url', $lesson), $data + [
        'mime_type' => 'video/mp4',
        'size' => 500 * 1024 * 1024,
    ]);
}

function pendingUploadPath(Lesson $lesson): ?string
{
    return session("video_uploads.{$lesson->id}");
}

it('gives the course owner a signed URL to upload the video straight to the S3 storage', function () {
    $this->actingAs($this->teacher);
    $response = requestUploadUrl($this->lesson);

    $path = pendingUploadPath($this->lesson);

    $response->assertOk()->assertJson([
        'url' => "https://s3.test/app/{$path}?X-Amz-Signature=fake",
        'method' => 'PUT',
        'headers' => ['Content-Type' => 'video/mp4'],
    ]);
    expect($path)->toStartWith("organizations/{$this->organization->id}/videos/")
        ->toEndWith('/source.mp4');
});

it('lets an admin of the organisation upload to any course', function () {
    $admin = User::factory()->create();
    Membership::factory()->admin()->for($this->organization)->for($admin)->create();

    $this->actingAs($admin);
    requestUploadUrl($this->lesson)->assertOk();
});

it('refuses other teachers, and does not find the lesson from another organisation', function () {
    $colleague = User::factory()->create();
    Membership::factory()->teacher()->for($this->organization)->for($colleague)->create();
    $outsider = User::factory()->create();
    $otherOrganization = Organization::factory()->create();
    Membership::factory()->admin()->for($otherOrganization)->for($outsider)->create();

    $this->actingAs($colleague);
    requestUploadUrl($this->lesson)->assertForbidden();
    $this->actingAs($outsider)->withSession(['current_organization_id' => $otherOrganization->id]);
    requestUploadUrl($this->lesson)->assertNotFound();
});

it('refuses an upload URL for a lesson from another organization', function () {
    $foreignOrganization = Organization::factory()->create();
    $foreignCourse = Course::factory()->for($foreignOrganization)->create();
    $foreignLesson = Lesson::factory()->for($foreignCourse)->create();

    $this->actingAs($this->teacher);
    requestUploadUrl($foreignLesson)->assertNotFound();
});

it('refuses guests', function () {
    requestUploadUrl($this->lesson)->assertUnauthorized();
});

it('only accepts video formats up to the size limit', function () {
    $this->actingAs($this->teacher);

    requestUploadUrl($this->lesson, ['mime_type' => 'application/pdf'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['mime_type' => 'Upload an MP4, WebM, MOV or MKV video.']);

    requestUploadUrl($this->lesson, ['size' => config('videos.max_upload_bytes') + 1])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('size');
});

it('refuses a second video on the same lesson', function () {
    Video::factory()->for($this->lesson)->create();

    $this->actingAs($this->teacher);
    requestUploadUrl($this->lesson)->assertConflict();
});

it('creates the video and queues its transcoding once the file is on the S3 storage', function () {
    Queue::fake();
    $this->actingAs($this->teacher);
    requestUploadUrl($this->lesson)->assertOk();
    $path = pendingUploadPath($this->lesson);
    Storage::disk('s3')->put($path, str_repeat('x', 2048));

    $response = $this->postJson(route('lessons.video.store', $this->lesson), ['language' => 'en']);

    $video = $this->lesson->video()->firstOrFail();
    $response->assertCreated()->assertJson(['id' => $video->id, 'status' => 'uploaded']);
    expect($video)
        ->status->toBe(VideoStatus::Uploaded)
        ->source_path->toBe($path)
        ->size_bytes->toBe(2048)
        ->language->toBe(VideoLanguage::English)
        ->organization_id->toBe($this->organization->id)
        ->and(pendingUploadPath($this->lesson))->toBeNull();
    Queue::assertPushedOn('transcoding', TranscodeVideo::class, fn (TranscodeVideo $job) => $job->video->is($video));
});

it('refuses to create the video before the file is uploaded', function () {
    $this->actingAs($this->teacher);

    $this->postJson(route('lessons.video.store', $this->lesson), ['language' => 'fr'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['video' => 'The video has not been uploaded.']);

    requestUploadUrl($this->lesson)->assertOk();

    $this->postJson(route('lessons.video.store', $this->lesson), ['language' => 'fr'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('video');
    expect(Video::count())->toBe(0);
});

it('deletes an uploaded file that is larger than announced', function () {
    $this->actingAs($this->teacher);
    requestUploadUrl($this->lesson, ['size' => 100])->assertOk();
    $path = pendingUploadPath($this->lesson);
    Storage::disk('s3')->put($path, str_repeat('x', 4096));
    config(['videos.max_upload_bytes' => 1024]);

    $this->postJson(route('lessons.video.store', $this->lesson), ['language' => 'fr'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('video');

    Storage::disk('s3')->assertMissing($path);
    expect(Video::count())->toBe(0);
});

it('refuses an empty uploaded file and deletes it', function () {
    $this->actingAs($this->teacher);
    requestUploadUrl($this->lesson, ['size' => 100])->assertOk();
    $path = pendingUploadPath($this->lesson);
    Storage::disk('s3')->put($path, '');

    $this->postJson(route('lessons.video.store', $this->lesson), ['language' => 'fr'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['video' => 'The video file is empty.']);

    Storage::disk('s3')->assertMissing($path);
    expect(Video::count())->toBe(0);
});

describe('video storage quota (#40)', function () {
    beforeEach(function () {
        $this->organization->update(['video_storage_quota_bytes' => 10_000]);
        // A video of another lesson of the organisation already takes 6 000 bytes.
        Video::factory()->for(Lesson::factory()->for($this->lesson->course))->create([
            'organization_id' => $this->organization->id,
            'size_bytes' => 6_000,
        ]);
    });

    it('refuses an upload URL for a video larger than the storage left', function () {
        $this->actingAs($this->teacher);

        requestUploadUrl($this->lesson, ['size' => 4_001])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('video');

        expect(pendingUploadPath($this->lesson))->toBeNull();
    });

    it('accepts a video that exactly fills the storage left', function () {
        Queue::fake();
        $this->actingAs($this->teacher);
        requestUploadUrl($this->lesson, ['size' => 4_000])->assertOk();
        Storage::disk('s3')->put(pendingUploadPath($this->lesson), str_repeat('x', 4_000));

        $this->postJson(route('lessons.video.store', $this->lesson), ['language' => 'fr'])->assertCreated();

        expect($this->lesson->video()->value('size_bytes'))->toBe(4_000);
    });

    it('deletes an uploaded file that turns out larger than the storage left', function () {
        Queue::fake();
        $this->actingAs($this->teacher);
        requestUploadUrl($this->lesson, ['size' => 100])->assertOk();
        $path = pendingUploadPath($this->lesson);
        Storage::disk('s3')->put($path, str_repeat('x', 4_001));

        $this->postJson(route('lessons.video.store', $this->lesson), ['language' => 'fr'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('video');

        Storage::disk('s3')->assertMissing($path);
        expect($this->lesson->video()->exists())->toBeFalse()
            ->and(pendingUploadPath($this->lesson))->toBeNull();
        Queue::assertNothingPushed();
    });

    it('does not count the videos of other organisations', function () {
        $other = Organization::factory()->create();
        $otherCourse = Course::factory()->for($other)->create();
        Video::factory()->for(Lesson::factory()->for($otherCourse))->create([
            'organization_id' => $other->id,
            'size_bytes' => 1_000_000,
        ]);

        $this->actingAs($this->teacher);
        requestUploadUrl($this->lesson, ['size' => 4_000])->assertOk();
    });

    it('deletes an upload that was never finalised with store() the next day', function () {
        $this->actingAs($this->teacher);
        requestUploadUrl($this->lesson, ['size' => 3_000])->assertOk();
        $path = pendingUploadPath($this->lesson);
        // The browser sent the file, then the tab was closed before store().
        Storage::disk('s3')->put($path, str_repeat('x', 3_000));

        $this->artisan('videos:delete-unclaimed-uploads')->assertSuccessful();
        Storage::disk('s3')->assertExists($path);

        $this->travel(25)->hours();
        $this->artisan('videos:delete-unclaimed-uploads')->assertSuccessful();

        Storage::disk('s3')->assertMissing($path);
        expect(Video::count())->toBe(1);
    });

    it('frees the space when the lesson and its video are deleted', function () {
        $this->actingAs($this->teacher);
        requestUploadUrl($this->lesson, ['size' => 5_000])->assertUnprocessable();

        Video::query()->where('size_bytes', 6_000)->firstOrFail()->lesson->delete();

        requestUploadUrl($this->lesson, ['size' => 5_000])->assertOk();
    });
});
