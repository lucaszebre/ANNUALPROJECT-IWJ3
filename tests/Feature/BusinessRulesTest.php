<?php

/*
 * The business rules of the project brief (PDF › Règles importantes), one `describe` per rule,
 * in the order of the README. Every rule has at least one test here; the detailed cases live in
 * the feature tests of each area. Real Docker runs of the sandbox are in tests/Integration.
 */

use App\Enums\CodeLanguage;
use App\Enums\CommentStatus;
use App\Enums\CourseStatus;
use App\Enums\JobQueue;
use App\Enums\MemberRole;
use App\Enums\SubmissionStatus;
use App\Enums\VideoStatus;
use App\Jobs\RunSubmission;
use App\Livewire\ExerciseEditor;
use App\Livewire\Lessons\CommentModeration;
use App\Livewire\Lessons\LessonComments;
use App\Models\Comment;
use App\Models\Course;
use App\Models\Exercise;
use App\Models\ExerciseTest;
use App\Models\Lesson;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\Submission;
use App\Models\User;
use App\Models\Video;
use App\Sandbox\SandboxRunner;
use App\Support\CodeRunQuota;
use App\Support\CurrentOrganization;
use Illuminate\Database\QueryException;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

function businessRulesMember(Organization $organization, MemberRole $role = MemberRole::Student): User
{
    $user = User::factory()->create();
    Membership::factory()->for($organization)->for($user)->create(['role' => $role]);

    return $user;
}

/**
 * A Python submission to an exercise with one test that sends "1" and expects "1" back.
 */
function businessRulesSubmission(Lesson $lesson, int $timeLimitMs = 2000): Submission
{
    $exercise = Exercise::factory()->for($lesson)->create([
        'language' => CodeLanguage::Python,
        'time_limit_ms' => $timeLimitMs,
        'memory_limit_mb' => 128,
    ]);
    ExerciseTest::factory()->for($exercise)->create(['stdin' => "1\n", 'expected_stdout' => "1\n"]);

    return Submission::factory()->for($exercise)->create(['code' => 'print(input())']);
}

beforeEach(function () {
    Storage::fake('s3');
    Storage::fake('s3_signing')->buildTemporaryUrlsUsing(
        fn (string $path) => "https://s3.test/app/{$path}?X-Amz-Signature=fake",
    );

    $this->organization = Organization::factory()->create();
    $this->withSession(['current_organization_id' => $this->organization->id]);

    $this->teacher = businessRulesMember($this->organization, MemberRole::Teacher);
    $this->course = Course::factory()->published()->for($this->organization)->create(['owner_id' => $this->teacher->id]);
    $this->lesson = Lesson::factory()->for($this->course)->create();

    $this->student = businessRulesMember($this->organization);
    $this->course->students()->attach($this->student);
});

describe('a user must be logged in to comment, submit code or access private content', function () {
    it('sends a visitor to the login page from :dataset', function (string $method, string $route, string $model) {
        $parameter = $model === 'video' ? Video::factory()->ready()->for($this->lesson)->create() : $this->{$model};

        $this->call($method, route($route, $parameter))->assertRedirect(route('login'));
    })->with([
        'a lesson' => ['GET', 'lessons.show', 'lesson'],
        'the completion of a lesson' => ['POST', 'lessons.complete', 'lesson'],
        'a video' => ['GET', 'videos.hls.master', 'video'],
        'the start of a course' => ['GET', 'courses.start', 'course'],
    ]);

    it('does not record a lesson completion for a visitor', function () {
        $this->post(route('lessons.complete', $this->lesson));

        $this->assertDatabaseCount('lesson_completions', 0);
    });

    it('refuses a comment from a visitor', function () {
        Livewire::test(LessonComments::class, ['lesson' => $this->lesson])->assertForbidden();

        expect($this->lesson->comments()->count())->toBe(0);
    });

    it('refuses a code submission from a visitor', function () {
        Queue::fake();
        $exercise = Exercise::factory()->for($this->lesson)->create();

        Livewire::test(ExerciseEditor::class, ['exercise' => $exercise])->assertForbidden();

        expect(Submission::query()->count())->toBe(0);
        Queue::assertNothingPushed();
    });
});

describe('a course must contain at least one lesson before it is published', function () {
    it('keeps an empty course in draft when its owner publishes it', function () {
        $course = Course::factory()->for($this->organization)->create(['owner_id' => $this->teacher->id]);

        $this->actingAs($this->teacher)
            ->post(route('courses.publish', $course))
            ->assertSessionHasErrors('course');

        expect($course->refresh())
            ->status->toBe(CourseStatus::Draft)
            ->published_at->toBeNull();
    });

    it('publishes the course once it has a lesson', function () {
        $course = Course::factory()->for($this->organization)->create(['owner_id' => $this->teacher->id]);
        Lesson::factory()->for($course)->create();

        $this->actingAs($this->teacher)
            ->post(route('courses.publish', $course))
            ->assertSessionHasNoErrors();

        expect($course->refresh()->status)->toBe(CourseStatus::Published);
    });

    it('refuses to delete the last lesson of a published course', function () {
        $this->actingAs($this->teacher)
            ->delete(route('lessons.destroy', $this->lesson))
            ->assertSessionHasErrors('lesson');

        expect($this->course->lessons()->count())->toBe(1);
    });
});

describe('a lesson can contain a video, text, an exercise, or any combination of the three', function () {
    it('lets a teacher add a lesson without text', function () {
        $this->actingAs($this->teacher)
            ->post(route('lessons.store', $this->course), ['title' => 'Vidéo seule'])
            ->assertSessionHasNoErrors();

        expect($this->course->lessons()->where('title', 'Vidéo seule')->first())
            ->not->toBeNull()
            ->content->toBeNull();
    });

    it('shows a lesson made of :dataset', function (bool $text, bool $video, bool $exercise) {
        $lesson = Lesson::factory()->for($this->course)->create(['content' => $text ? '## Le texte' : null]);
        $lessonVideo = $video ? Video::factory()->ready()->for($lesson)->create() : null;

        if ($exercise) {
            Exercise::factory()->for($lesson)->create();
        }

        $response = $this->actingAs($this->student)->get(route('lessons.show', $lesson))->assertOk();

        $text
            ? $response->assertSee('<h2>Le texte</h2>', false)
            : $response->assertDontSee('<h2>Le texte</h2>', false);
        $lessonVideo
            ? $response->assertSee($lessonVideo->playlistUrl())
            : $response->assertSee('Cette leçon ne contient pas de vidéo.');
        expect($lesson->exercise()->exists())->toBe($exercise);
    })->with([
        'text only' => [true, false, false],
        'a video only' => [false, true, false],
        'an exercise only' => [false, false, true],
        'text and a video' => [true, true, false],
        'text and an exercise' => [true, false, true],
        'a video and an exercise' => [false, true, true],
        'all three' => [true, true, true],
    ]);
});

describe('a video is only visible once its transcoding is finished', function () {
    it('does not show a video that is :dataset', function (VideoStatus $status) {
        $video = Video::factory()->for($this->lesson)->create(['status' => $status]);

        $this->actingAs($this->student)
            ->get(route('lessons.show', $this->lesson))
            ->assertOk()
            ->assertDontSee($video->playlistUrl());

        $this->actingAs($this->student)
            ->get(route('videos.hls.master', $video))
            ->assertNotFound();

        expect(Video::ready()->whereKey($video->id)->exists())->toBeFalse();
    })->with([
        'uploaded' => VideoStatus::Uploaded,
        'processing' => VideoStatus::Processing,
        'failed' => VideoStatus::Failed,
    ]);

    it('shows the video once it is ready', function () {
        $video = Video::factory()->ready()->for($this->lesson)->create();
        Storage::disk('s3')->put($video->hls_path, "#EXTM3U\n");

        $this->actingAs($this->student)
            ->get(route('lessons.show', $this->lesson))
            ->assertOk()
            ->assertSee($video->playlistUrl());

        $this->actingAs($this->student)
            ->get(route('videos.hls.master', $video))
            ->assertOk();

        expect(Video::ready()->whereKey($video->id)->exists())->toBeTrue();
    });
});

describe('a lesson stays locked until its prerequisites are validated; prerequisites cannot form a cycle', function () {
    it('keeps a lesson locked until every prerequisite is completed', function () {
        $second = Lesson::factory()->for($this->course)->create();
        $locked = Lesson::factory()->for($this->course)->create();
        $locked->prerequisites()->attach([$this->lesson->id, $second->id]);
        $programme = route('courses.show', $this->course).'#programme';

        $this->actingAs($this->student);

        $this->get(route('lessons.show', $locked))->assertRedirect($programme);
        $this->post(route('lessons.complete', $locked))->assertForbidden();

        $this->post(route('lessons.complete', $this->lesson))->assertRedirect();
        $this->get(route('lessons.show', $locked))->assertRedirect($programme);

        $this->post(route('lessons.complete', $second))->assertRedirect();
        $this->get(route('lessons.show', $locked))->assertOk();
    });

    it('does not lock a lesson for the staff of the course', function () {
        $locked = Lesson::factory()->for($this->course)->create();
        $locked->prerequisites()->attach($this->lesson);

        $this->actingAs($this->teacher)->get(route('lessons.show', $locked))->assertOk();
    });

    it('refuses a lesson that requires itself', function () {
        $this->lesson->prerequisites()->attach($this->lesson);
    })->throws(QueryException::class, 'lesson_prerequisites_not_self');

    it('refuses prerequisites that would close :dataset', function (int $length) {
        // A chain where each lesson requires the previous one; the first one requiring the last closes the loop.
        $last = $this->lesson;

        foreach (range(2, $length) as $ignored) {
            $next = Lesson::factory()->for($this->course)->create();
            $next->prerequisites()->attach($last);
            $last = $next;
        }

        $this->actingAs($this->teacher)
            ->put(route('lessons.prerequisites.update', $this->lesson), ['prerequisite_ids' => [$last->id]])
            ->assertSessionHasErrors('prerequisite_ids');

        expect($this->lesson->prerequisites()->count())->toBe(0);
    })->with([
        'a cycle of two lessons (A → B → A)' => 2,
        'a cycle of three lessons (A → B → C → A)' => 3,
    ]);

    it('accepts prerequisites that form no cycle', function () {
        $second = Lesson::factory()->for($this->course)->create();

        $this->actingAs($this->teacher)
            ->put(route('lessons.prerequisites.update', $second), ['prerequisite_ids' => [$this->lesson->id]])
            ->assertSessionHasNoErrors();

        expect($second->prerequisites()->pluck('lessons.id')->all())->toBe([$this->lesson->id]);
    });

    it('refuses a prerequisite from another course', function () {
        $otherCourse = Course::factory()->for($this->organization)->create(['owner_id' => $this->teacher->id]);
        $foreign = Lesson::factory()->for($otherCourse)->create();

        $this->actingAs($this->teacher)
            ->put(route('lessons.prerequisites.update', $this->lesson), ['prerequisite_ids' => [$foreign->id]])
            ->assertSessionHasErrors('prerequisite_ids');

        expect($this->lesson->prerequisites()->count())->toBe(0);
    });
});

describe('submitted code only runs in an isolated sandbox, with no network and with CPU, memory and time limits', function () {
    // Real Docker runs (no network, limits enforced) are in tests/Integration/SandboxRunnerTest.php.
    arch('runs submitted code only from the RunSubmission job')
        ->expect(SandboxRunner::class)
        ->toOnlyBeUsedIn(RunSubmission::class);

    it('grades submitted code on the sandbox queue, never in the web request', function () {
        Queue::fake();
        $submission = businessRulesSubmission($this->lesson);

        RunSubmission::dispatch($submission);

        Queue::assertPushedOn(JobQueue::Sandbox->value, RunSubmission::class);
        expect($submission->refresh()->status)->toBe(SubmissionStatus::Queued);
    });

    it('runs the code in a container with no network and with CPU, memory and time limits', function () {
        Process::fake(fn () => Process::result("1\n"));
        $submission = businessRulesSubmission($this->lesson);

        RunSubmission::dispatchSync($submission);

        Process::assertRan(function (PendingProcess $process) {
            $command = implode(' ', (array) $process->command);

            return collect([
                '--network none', '--cpus 0.5', '--memory 128m', '--memory-swap 128m',
                '--pids-limit 64', '--read-only', '--cap-drop ALL', 'SANDBOX_TIMEOUT=2.000',
            ])->every(fn (string $flag) => str_contains($command, $flag));
        });
        expect($submission->refresh()->status)->toBe(SubmissionStatus::Passed);
    });

    it('fails a submission killed at its time limit and marks the test as timed out', function () {
        // 137 = SIGKILL, which the container's run script sends at the time limit.
        Process::fake(fn () => Process::result('', '', 137));
        $submission = businessRulesSubmission($this->lesson, timeLimitMs: 0);

        RunSubmission::dispatchSync($submission);

        expect($submission->refresh()->status)->toBe(SubmissionStatus::Failed)
            ->and($submission->results()->sole()->timed_out)->toBeTrue();
    });
});

describe('comments must follow moderation rules', function () {
    it('lets only the staff of the course moderate a comment', function () {
        app(CurrentOrganization::class)->set($this->organization->id);
        $comment = Comment::factory()->for($this->lesson)->for($this->student, 'user')->create();
        $colleague = businessRulesMember($this->organization, MemberRole::Teacher);
        $admin = businessRulesMember($this->organization, MemberRole::Admin);

        expect(Gate::forUser($this->teacher)->allows('moderate', $comment))->toBeTrue()
            ->and(Gate::forUser($admin)->allows('moderate', $comment))->toBeTrue()
            ->and(Gate::forUser($colleague)->allows('moderate', $comment))->toBeFalse()
            ->and(Gate::forUser($this->student)->allows('moderate', $comment))->toBeFalse();
    });

    it('hides a moderated comment, even from its author', function () {
        app(CurrentOrganization::class)->set($this->organization->id);
        $comment = Comment::factory()->for($this->lesson)->for($this->student, 'user')->create();

        $comment->update(['status' => CommentStatus::Hidden]);

        expect(Gate::forUser($this->student)->allows('view', $comment))->toBeFalse()
            ->and(Gate::forUser($this->student)->allows('update', $comment))->toBeFalse()
            ->and(Gate::forUser($this->teacher)->allows('view', $comment))->toBeFalse();
    });

    it('hides a comment that fails the content filter until a moderator reviews it', function () {
        app(CurrentOrganization::class)->set($this->organization->id);
        config(['comments.banned_words' => ['interdit']]);

        Livewire::actingAs($this->student)
            ->test(LessonComments::class, ['lesson' => $this->lesson])
            ->set('body', 'Un mot interdit ici.')
            ->call('postComment')
            ->assertHasNoErrors()
            ->assertDontSee('Un mot interdit ici.');

        expect(Comment::query()->sole()->status)->toBe(CommentStatus::Hidden);

        Livewire::actingAs($this->teacher)
            ->test(CommentModeration::class, ['lesson' => $this->lesson])
            ->assertSee('Un mot interdit ici.');
    });

    it('lets a student report a comment to the moderators of the course', function () {
        app(CurrentOrganization::class)->set($this->organization->id);
        $author = businessRulesMember($this->organization);
        $this->course->students()->attach($author);
        $comment = Comment::factory()->for($this->lesson)->for($author, 'user')->create();

        Livewire::actingAs($this->student)
            ->test(LessonComments::class, ['lesson' => $this->lesson])
            ->call('startReport', $comment->id)
            ->set('reportReason', 'offensive')
            ->call('report')
            ->assertHasNoErrors();

        expect($comment->reports()->sole())
            ->user_id->toBe($this->student->id)
            ->reason->toBe('offensive');

        Livewire::actingAs($this->teacher)
            ->test(CommentModeration::class, ['lesson' => $this->lesson])
            ->assertSee($comment->body);
    });

    it('only allows one level of replies', function () {
        app(CurrentOrganization::class)->set($this->organization->id);
        $comment = Comment::factory()->for($this->lesson)->for($this->student, 'user')->create();

        $component = Livewire::actingAs($this->teacher)
            ->test(LessonComments::class, ['lesson' => $this->lesson])
            ->set('replyBody', 'Une réponse.')
            ->call('reply', $comment->id)
            ->assertHasNoErrors();

        $reply = $comment->replies()->sole();

        $component->set('replyBody', 'Une réponse à la réponse.')
            ->call('reply', $reply->id)
            ->assertForbidden();

        expect($reply->replies()->count())->toBe(0);
    });
});

describe('teachers can only edit their own courses, unless they are an administrator', function () {
    it('answers :dataset when they edit a course and its lessons', function (string $who, bool $allowed) {
        $user = $who === 'owner' ? $this->teacher : businessRulesMember($this->organization, MemberRole::from($who));

        $this->actingAs($user);
        $course = $this->put(route('courses.update', $this->course), ['title' => 'Nouveau titre']);
        $lesson = $this->put(route('lessons.update', $this->lesson), ['title' => 'Nouvelle leçon']);

        if ($allowed) {
            $course->assertSessionHasNoErrors();
            $lesson->assertSessionHasNoErrors();
        } else {
            $course->assertForbidden();
            $lesson->assertForbidden();
        }

        expect($this->course->refresh()->title === 'Nouveau titre')->toBe($allowed)
            ->and($this->lesson->refresh()->title === 'Nouvelle leçon')->toBe($allowed);
    })->with([
        'the owner' => ['owner', true],
        'an administrator' => ['admin', true],
        'another teacher' => ['teacher', false],
        'a student' => ['student', false],
    ]);

    it('forbids another teacher to publish, unpublish or delete the course', function () {
        $colleague = businessRulesMember($this->organization, MemberRole::Teacher);

        $this->actingAs($colleague);
        $this->delete(route('courses.unpublish', $this->course))->assertForbidden();
        $this->delete(route('courses.destroy', $this->course))->assertForbidden();
        $this->delete(route('lessons.destroy', $this->lesson))->assertForbidden();

        expect($this->course->refresh())
            ->status->toBe(CourseStatus::Published)
            ->trashed()->toBeFalse();
    });
});

describe('the data of an organisation is never accessible from another organisation', function () {
    it('gives a 404 to an administrator of another organisation on :dataset', function (string $method, string $route, string $model) {
        $other = Organization::factory()->create();
        $admin = businessRulesMember($other, MemberRole::Admin);
        $parameter = $model === 'video' ? Video::factory()->ready()->for($this->lesson)->create() : $this->{$model};

        $this->actingAs($admin)
            ->withSession(['current_organization_id' => $other->id])
            ->call($method, route($route, $parameter), ['title' => 'Piraté'])
            ->assertNotFound();

        expect($this->course->refresh()->title)->not->toBe('Piraté')
            ->and($this->lesson->refresh()->title)->not->toBe('Piraté');
    })->with([
        'a lesson' => ['GET', 'lessons.show', 'lesson'],
        'the completion of a lesson' => ['POST', 'lessons.complete', 'lesson'],
        'a video' => ['GET', 'videos.hls.master', 'video'],
        'the upload of a video' => ['POST', 'lessons.video.upload-url', 'lesson'],
        'editing a course' => ['PUT', 'courses.update', 'course'],
        'publishing a course' => ['POST', 'courses.publish', 'course'],
        'deleting a course' => ['DELETE', 'courses.destroy', 'course'],
        'adding a lesson' => ['POST', 'lessons.store', 'course'],
        'editing a lesson' => ['PUT', 'lessons.update', 'lesson'],
        'deleting a lesson' => ['DELETE', 'lessons.destroy', 'lesson'],
    ]);

    it('does not let a member put an organisation they do not belong to in their session', function () {
        $other = Organization::factory()->create();
        $outsider = businessRulesMember($other, MemberRole::Admin);

        $this->actingAs($outsider)
            ->withSession(['current_organization_id' => $this->organization->id])
            ->get(route('lessons.show', $this->lesson))
            ->assertRedirect(route('organizations.select'))
            ->assertSessionMissing('current_organization_id')
            ->assertSessionHasErrors('organization_id');
    });

    it('only lists the rows of the current organisation', function () {
        $other = Organization::factory()->create();
        $foreignCourse = Course::factory()->for($other)->create();
        Lesson::factory()->for($foreignCourse)->create();

        app(CurrentOrganization::class)->set($this->organization->id);

        expect(Course::pluck('id')->all())->toBe([$this->course->id])
            ->and(Lesson::pluck('id')->all())->toBe([$this->lesson->id]);
    });
});

describe('each organisation has quotas (video storage, code executions)', function () {
    describe('video storage', function () {
        beforeEach(function () {
            Queue::fake();
            Storage::disk('s3_signing')->buildTemporaryUploadUrlsUsing(
                fn (string $path) => ['url' => "https://s3.test/app/{$path}?X-Amz-Signature=fake", 'headers' => []],
            );

            // 10 000 bytes, of which a video of another lesson already takes 6 000.
            $this->organization->update(['video_storage_quota_bytes' => 10_000]);
            Video::factory()->for(Lesson::factory()->for($this->course))->create(['size_bytes' => 6_000]);

            $this->actingAs($this->teacher);
        });

        it('refuses a video upload that goes over the storage quota of the organisation', function () {
            $this->postJson(route('lessons.video.upload-url', $this->lesson), ['mime_type' => 'video/mp4', 'size' => 4_001])
                ->assertUnprocessable()
                ->assertJsonValidationErrors('video');

            expect($this->lesson->video()->exists())->toBeFalse();
        });

        it('deletes an uploaded file that turns out larger than announced and than the storage left', function () {
            $this->postJson(route('lessons.video.upload-url', $this->lesson), ['mime_type' => 'video/mp4', 'size' => 100])
                ->assertOk();
            $path = session("video_uploads.{$this->lesson->id}");
            Storage::disk('s3')->put($path, str_repeat('x', 4_001));

            $this->postJson(route('lessons.video.store', $this->lesson), ['language' => 'fr'])
                ->assertUnprocessable()
                ->assertJsonValidationErrors('video');

            Storage::disk('s3')->assertMissing($path);
            expect($this->lesson->video()->exists())->toBeFalse();
            Queue::assertNothingPushed();
        });

        it('counts the video storage of each organisation separately', function () {
            $otherCourse = Course::factory()->for(Organization::factory())->create();
            Video::factory()->for(Lesson::factory()->for($otherCourse))->create(['size_bytes' => 1_000_000]);

            // Exactly the 4 000 bytes left: the other organisation's video does not count.
            $this->postJson(route('lessons.video.upload-url', $this->lesson), ['mime_type' => 'video/mp4', 'size' => 4_000])
                ->assertOk();
        });
    });

    it('refuses a code run once the monthly quota of the organisation is used', function () {
        Queue::fake();
        $this->organization->update(['code_runs_quota_monthly' => 1]);
        $exercise = Exercise::factory()->for($this->lesson)->create();
        app(CurrentOrganization::class)->set($this->organization->id);

        Livewire::actingAs($this->student)
            ->test(ExerciseEditor::class, ['exercise' => $exercise])
            ->set('code', 'print(1)')
            ->call('submit')
            ->assertHasNoErrors();

        // Graded, so the next run is not refused for waiting on this one.
        Submission::query()->update(['status' => SubmissionStatus::Failed]);

        Livewire::actingAs($this->student)
            ->test(ExerciseEditor::class, ['exercise' => $exercise])
            ->set('code', 'print(2)')
            ->call('submit')
            ->assertHasErrors(['code' => 'Votre organisation a utilisé toutes ses exécutions de code pour ce mois-ci.']);

        expect(Submission::query()->count())->toBe(1);
        Queue::assertPushed(RunSubmission::class, 1);
    });

    it('counts the code runs of each organisation separately', function () {
        Queue::fake();
        // Another organisation has used up its runs (created before any organisation is selected,
        // as the tenancy guard refuses another organisation's rows).
        $foreign = Submission::factory()->create(['status' => SubmissionStatus::Passed]);
        $other = Organization::findOrFail($foreign->organization_id);
        $other->update(['code_runs_quota_monthly' => 1]);

        $this->organization->update(['code_runs_quota_monthly' => 1]);
        $exercise = Exercise::factory()->for($this->lesson)->create();
        app(CurrentOrganization::class)->set($this->organization->id);

        Livewire::actingAs($this->student)
            ->test(ExerciseEditor::class, ['exercise' => $exercise])
            ->set('code', 'print(1)')
            ->call('submit')
            ->assertHasNoErrors();

        $quota = app(CodeRunQuota::class);
        expect($quota->used($this->organization))->toBe(1)
            ->and($quota->used($other))->toBe(1);
        Queue::assertPushed(RunSubmission::class, 1);
    });
});
