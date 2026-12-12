<?php

use App\Jobs\DeleteVideoFiles;
use App\Models\Course;
use App\Models\Lesson;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\User;
use App\Models\Video;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * The files of a lesson's video are deleted from the storage with the lesson (#100).
 */
beforeEach(function () {
    Storage::fake('s3');

    $this->organization = Organization::factory()->create();
    $this->withSession(['current_organization_id' => $this->organization->id]);

    $this->teacher = User::factory()->create();
    Membership::factory()->teacher()->for($this->organization)->for($this->teacher)->create();

    $this->course = Course::factory()->for($this->organization)->create(['owner_id' => $this->teacher->id]);
});

/**
 * A transcoded video with its source, HLS files and thumbnail on the fake s3 disk.
 */
function storedVideo(Lesson $lesson): Video
{
    $video = Video::factory()->ready()->for($lesson)->create(['organization_id' => $lesson->organization_id]);
    $directory = $video->directory();

    foreach (['source.mp4', 'thumbnail.jpg', 'hls/master.m3u8', 'hls/360p/index.m3u8', 'hls/360p/segment_000.ts'] as $file) {
        Storage::disk('s3')->put("{$directory}/{$file}", 'bytes');
    }

    return $video;
}

function runDefaultQueue(): void
{
    Artisan::call('queue:work', ['connection' => 'database', '--queue' => 'default', '--stop-when-empty' => true, '--sleep' => 0]);
}

it('deletes the source, the HLS files and the thumbnail of the video with the lesson', function () {
    [$lesson, $other] = Lesson::factory()->count(2)->for($this->course)->create();
    $video = storedVideo($lesson);
    $otherVideo = storedVideo($other);

    $this->actingAs($this->teacher)->delete(route('lessons.destroy', $lesson))->assertSessionHasNoErrors();
    runDefaultQueue();

    expect(Video::whereKey($video->id)->exists())->toBeFalse()
        ->and(Storage::disk('s3')->allFiles($video->directory()))->toBe([])
        ->and(Storage::disk('s3')->allFiles($otherVideo->directory()))->toHaveCount(5)
        ->and(DB::table('failed_jobs')->count())->toBe(0);
});

it('deletes a lesson without a video', function () {
    $lesson = Lesson::factory()->for($this->course)->create();

    $this->actingAs($this->teacher)->delete(route('lessons.destroy', $lesson))->assertSessionHasNoErrors();

    expect(Lesson::whereKey($lesson->id)->exists())->toBeFalse()
        ->and(DB::table('jobs')->count())->toBe(0);
});

it('keeps the files when the deletion is rolled back', function () {
    $course = Course::factory()->published()->for($this->organization)->create(['owner_id' => $this->teacher->id]);
    $lesson = Lesson::factory()->for($course)->create();
    $video = storedVideo($lesson);

    // The last lesson of a published course cannot be deleted.
    $this->actingAs($this->teacher)->delete(route('lessons.destroy', $lesson))->assertSessionHasErrors('lesson');
    runDefaultQueue();

    expect(Video::whereKey($video->id)->exists())->toBeTrue()
        ->and(DB::table('jobs')->count())->toBe(0)
        ->and(Storage::disk('s3')->allFiles($video->directory()))->toHaveCount(5);
});

it('deletes the files of a video deleted on its own', function () {
    $video = storedVideo(Lesson::factory()->for($this->course)->create());

    $video->delete();
    runDefaultQueue();

    expect(Storage::disk('s3')->allFiles($video->directory()))->toBe([]);
});

it('deletes the files of the previous source when a video is given a new one', function () {
    $video = storedVideo(Lesson::factory()->for($this->course)->create());
    $previous = $video->directory();

    $video->update(['source_path' => "organizations/{$this->organization->id}/videos/new/source.mp4"]);
    runDefaultQueue();

    expect(Storage::disk('s3')->allFiles($previous))->toBe([]);
});

it('only deletes the folder of a video', function (string $directory) {
    new DeleteVideoFiles($directory);
})->with([
    'the root' => '.',
    'an organisation' => 'organizations/org',
    'every video' => 'organizations/org/videos',
    'a parent folder' => 'organizations/org/videos/..',
])->throws(InvalidArgumentException::class);

it('fails, so it is retried, when the storage cannot delete the folder', function () {
    $directory = 'organizations/org/videos/abc';

    $disk = Mockery::mock();

    $disk->shouldReceive('directoryExists')
        ->once()
        ->with($directory)
        ->andReturnTrue();

    $disk->shouldReceive('deleteDirectory')
        ->once()
        ->with($directory)
        ->andReturnFalse();

    Storage::shouldReceive('disk')
        ->once()
        ->with('s3')
        ->andReturn($disk);

    (new DeleteVideoFiles($directory))->handle();
})->throws(RuntimeException::class);
