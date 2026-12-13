<?php

use App\Enums\CompletionSource;
use App\Enums\SubmissionStatus;
use App\Jobs\RunSubmission;
use App\Livewire\ExerciseEditor;
use App\Models\Course;
use App\Models\Exercise;
use App\Models\ExerciseTest;
use App\Models\Lesson;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\Submission;
use App\Models\User;
use App\Support\CurrentOrganization;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

beforeEach(function () {
    $this->organization = Organization::factory()->create(['code_runs_quota_monthly' => 1000]);
    $teacher = User::factory()->create();
    Membership::factory()->teacher()->for($this->organization)->for($teacher)->create();

    $course = Course::factory()->published()->for($this->organization)->create(['owner_id' => $teacher->id]);
    $this->lesson = Lesson::factory()->for($course)->create();
    $this->exercise = Exercise::factory()->for($this->lesson)->create([
        'statement' => 'Print the sum of two integers.',
        'starter_code' => "a, b = map(int, input().split())\n",
    ]);
    $this->visible = ExerciseTest::factory()->for($this->exercise)->create([
        'position' => 1, 'name' => 'Small numbers', 'stdin' => "1 2\n", 'expected_stdout' => "3\n",
    ]);
    $this->hidden = ExerciseTest::factory()->hidden()->for($this->exercise)->create([
        'position' => 2, 'name' => 'Secret overflow case', 'stdin' => "424242 1\n", 'expected_stdout' => "424243\n",
    ]);

    $this->student = User::factory()->create();
    Membership::factory()->for($this->organization)->for($this->student)->create();
    $course->students()->attach($this->student);

    // Like a real request: the organisation is selected (the policies require it).
    app(CurrentOrganization::class)->set($this->organization->id);
    $this->actingAs($this->student)->withSession(['current_organization_id' => $this->organization->id]);
});

function editor(): Testable
{
    return Livewire::test(ExerciseEditor::class, ['exercise' => test()->exercise]);
}

/**
 * A graded submission of the student: the visible test passed or not, the hidden one failed.
 */
function gradedSubmission(bool $visiblePassed = false): Submission
{
    $submission = Submission::factory()->for(test()->exercise)->for(test()->student)->create([
        'code' => 'print(sum(map(int, input().split())) % 1000)',
        'status' => SubmissionStatus::Failed,
        'tests_passed' => (int) $visiblePassed,
        'tests_total' => 2,
        'finished_at' => now(),
    ]);
    $submission->results()->create([
        'exercise_test_id' => test()->visible->id, 'passed' => $visiblePassed,
        'actual_stdout' => $visiblePassed ? "3\n" : "4\n", 'stderr' => '', 'duration_ms' => 40, 'timed_out' => false,
    ]);
    $submission->results()->create([
        'exercise_test_id' => test()->hidden->id, 'passed' => false,
        'actual_stdout' => "243\n", 'stderr' => 'Traceback: secret stderr', 'duration_ms' => 40, 'timed_out' => false,
    ]);

    return $submission;
}

/**
 * Each `docker run` prints the next output; other docker commands succeed.
 */
function fakeSandboxOutputs(array $outputs): void
{
    Process::fake(function (PendingProcess $process) use (&$outputs) {
        return ($process->command[1] ?? null) === 'run' ? Process::result(array_shift($outputs)) : Process::result();
    });
}

describe('the editor', function () {
    it('shows the statement, the starter code and the visible examples, never the hidden test', function () {
        editor()
            ->assertSee('Print the sum of two integers.')
            ->assertSet('code', "a, b = map(int, input().split())\n")
            ->assertSee('Small numbers')
            ->assertDontSee('Secret overflow case')
            ->assertDontSee('424242')
            ->assertDontSee('424243');
    });

    it('starts from the code of the last submission', function () {
        gradedSubmission();

        editor()->assertSet('code', 'print(sum(map(int, input().split())) % 1000)');
    });

    it('refuses a student who is not enrolled', function () {
        $this->actingAs(User::factory()->create());

        editor()->assertForbidden();
    });
});

describe('submitting', function () {
    beforeEach(fn () => Queue::fake());

    it('queues a submission for the sandbox and polls until it is graded', function () {
        $component = editor()->set('code', 'print(3)')->call('submit')->assertHasNoErrors();

        $submission = Submission::query()->sole();

        expect($submission)
            ->user_id->toBe($this->student->id)
            ->organization_id->toBe($this->organization->id)
            ->code->toBe('print(3)')
            ->status->toBe(SubmissionStatus::Queued);

        Queue::assertPushed(RunSubmission::class, fn (RunSubmission $job) => $job->submission->is($submission));
        $component->assertSet('submissionId', $submission->id)
            ->assertSee('En attente d’un exécuteur')
            ->assertSeeHtml('wire:poll.1s');
    });

    it('stops polling and shows the results once graded', function () {
        $component = editor()->set('code', 'print(3)')->call('submit');
        Submission::query()->sole()->update(['status' => SubmissionStatus::Passed, 'tests_passed' => 2, 'tests_total' => 2]);

        $component->call('$refresh')
            ->assertSee('2 / 2 tests réussis')
            ->assertDontSeeHtml('wire:poll');
    });

    it('refuses a new run while the previous one is not graded', function () {
        editor()->set('code', 'print(3)')->call('submit')->call('submit')
            ->assertHasErrors(['code' => 'Attendez la fin de l’exécution précédente.']);

        expect(Submission::query()->count())->toBe(1);
    });

    it('refuses a new run from a second tab while the first one is not graded', function () {
        $firstTab = editor();
        $secondTab = editor();

        $firstTab->set('code', 'print(3)')->call('submit')->assertHasNoErrors();
        $secondTab->set('code', 'print(4)')->call('submit')
            ->assertHasErrors(['code' => 'Attendez la fin de l’exécution précédente.']);

        expect(Submission::query()->count())->toBe(1);
    });

    it('no longer blocks the student once a run is given up', function () {
        Submission::factory()->for($this->exercise)->for($this->student)->create([
            'status' => SubmissionStatus::Queued,
            'created_at' => now()->subMinutes(config('sandbox.stale_after_minutes') + 1),
        ]);

        // The page keeps waiting until submissions:expire-stale turns it into an error...
        editor()->assertSeeHtml('wire:poll')->assertDontSee('tests réussis')
            // ...but the student is not blocked meanwhile.
            ->set('code', 'print(3)')->call('submit')->assertHasNoErrors();

        Queue::assertPushed(RunSubmission::class, 1);
    });

    it('limits how many runs a student starts per minute', function () {
        config(['sandbox.runs_per_minute' => 2]);

        foreach (range(1, 2) as $run) {
            editor()->set('code', 'print(3)')->call('submit')->assertHasNoErrors();
            Submission::query()->where('user_id', $this->student->id)->update(['status' => SubmissionStatus::Failed]);
        }

        editor()->set('code', 'print(3)')->call('submit')->assertHasErrors('code')
            ->assertSee('Trop d’exécutions. Réessayez dans');
        Queue::assertPushed(RunSubmission::class, 2);

        $this->travel(61)->seconds();
        editor()->set('code', 'print(3)')->call('submit')->assertHasNoErrors();
    });

    it('does not count the runs the sandbox could not carry out against the quota', function () {
        $this->organization->update(['code_runs_quota_monthly' => 1]);
        Submission::factory()->for($this->exercise)->create(['status' => SubmissionStatus::Error]);

        editor()->set('code', 'print(3)')->call('submit')->assertHasNoErrors();
    });

    it('refuses empty code and code over the sandbox limit (in bytes)', function () {
        editor()->set('code', '')->call('submit')->assertHasErrors(['code' => 'required']);

        // 30 000 two-byte characters: under 64 K characters, over 64 KB.
        editor()->set('code', str_repeat('é', 33_000))->call('submit')
            ->assertHasErrors(['code' => 'Votre code est trop long (64 Ko au maximum).']);

        Queue::assertNothingPushed();
    });

    it('counts every run of the organisation this month against its quota', function () {
        $this->organization->update(['code_runs_quota_monthly' => 2]);
        // One run this month by someone else of the organisation, one last month (not counted).
        Submission::factory()->for($this->exercise)->create(['status' => SubmissionStatus::Passed]);
        Submission::factory()->for($this->exercise)->create(['status' => SubmissionStatus::Passed, 'created_at' => now()->subMonth()]);
        // Another organisation's runs are not counted either (created with no organisation
        // selected, as the tenancy guard refuses another organisation's rows).
        app(CurrentOrganization::class)->forget();
        Submission::factory()->create(['status' => SubmissionStatus::Passed]);
        app(CurrentOrganization::class)->set($this->organization->id);

        editor()->set('code', 'print(3)')->call('submit')->assertHasNoErrors();
        Submission::query()->where('user_id', $this->student->id)->update(['status' => SubmissionStatus::Failed]);

        editor()->set('code', 'print(3)')->call('submit')
            ->assertHasErrors(['code' => 'Votre organisation a utilisé toutes ses exécutions de code pour ce mois-ci.']);
        Queue::assertPushed(RunSubmission::class, 1);
    });
});

describe('the results', function () {
    it('shows what a visible test expected and printed, and only the outcome of a hidden one', function () {
        gradedSubmission();

        editor()
            ->assertSee('0 / 2 tests réussis')
            ->assertSee('Small numbers')
            ->assertSee('Votre sortie')
            ->assertSee('Test caché 2')
            ->assertDontSee('Secret overflow case')
            ->assertDontSee('424243')
            ->assertDontSee('243')
            ->assertDontSee('secret stderr');
    });

    it('lists the history and puts back the code of an earlier submission', function () {
        $first = gradedSubmission();
        $first->forceFill(['created_at' => now()->subHour()])->save();
        Submission::factory()->for($this->exercise)->for($this->student)->create([
            'code' => 'print(3)', 'status' => SubmissionStatus::Passed, 'tests_passed' => 2, 'tests_total' => 2,
        ]);

        editor()
            ->assertSee('Historique des soumissions')
            ->assertSet('code', 'print(3)')
            ->call('restore', $first->id)
            ->assertSet('code', $first->code)
            ->assertDispatched('exercise-code-restored', code: $first->code);
    });

    it('never restores or shows another student\'s submission', function () {
        $other = Submission::factory()->for($this->exercise)->create(['code' => 'print("theirs")']);

        editor()->assertSet('code', "a, b = map(int, input().split())\n")
            ->call('restore', $other->id)
            ->assertNotFound();
    });
});

describe('grading', function () {
    it('validates the lesson when every test passes', function () {
        fakeSandboxOutputs(["3\n", "424243\n"]);
        $submission = Submission::factory()->for($this->exercise)->for($this->student)->create();

        RunSubmission::dispatchSync($submission);

        expect($submission->fresh()->status)->toBe(SubmissionStatus::Passed)
            ->and($this->student->completedLessons()->sole())
            ->id->toBe($this->lesson->id)
            ->pivot->source->toBe(CompletionSource::Exercise->value);
    });

    it('does not validate the lesson when a test fails', function () {
        fakeSandboxOutputs(["3\n", "0\n"]);

        RunSubmission::dispatchSync(Submission::factory()->for($this->exercise)->for($this->student)->create());

        expect($this->student->completedLessons()->count())->toBe(0);
    });

    it('keeps the first completion of a lesson already validated', function () {
        $this->freezeTime();
        $this->student->completedLessons()->attach($this->lesson, [
            'source' => CompletionSource::Manual, 'created_at' => now()->subDay(), 'updated_at' => now()->subDay(),
        ]);
        fakeSandboxOutputs(["3\n", "424243\n"]);

        RunSubmission::dispatchSync(Submission::factory()->for($this->exercise)->for($this->student)->create());

        $completion = DB::table('lesson_completions')->sole();
        expect($completion->source)->toBe('manual')
            ->and($completion->created_at)->toBe(now()->subDay()->startOfSecond()->toDateTimeString());
    });
});

it('shows the exercise on its lesson page', function () {
    $this->get(route('lessons.show', $this->lesson))
        ->assertOk()
        ->assertSeeLivewire(ExerciseEditor::class)
        ->assertSee('Print the sum of two integers.');
});

it('shows no exercise on a lesson without one', function () {
    $other = Lesson::factory()->for($this->lesson->course)->create(['position' => 2]);

    $this->get(route('lessons.show', $other))
        ->assertOk()
        ->assertDontSeeLivewire(ExerciseEditor::class);
});

it('gives up the submissions no worker finished in time, in every organisation', function () {
    $queuedTooLong = now()->subMinutes(config('sandbox.stale_after_minutes') + 1);
    $runningTooLong = now()->subMinutes(config('sandbox.stale_running_minutes') + 1);
    $queued = Submission::factory()->for($this->exercise)->create(['status' => SubmissionStatus::Queued, 'created_at' => $queuedTooLong]);
    $died = Submission::factory()->for($this->exercise)->create([
        'status' => SubmissionStatus::Running, 'created_at' => $queuedTooLong, 'started_at' => $runningTooLong, 'tests_passed' => 1, 'tests_total' => 2,
    ]);
    $died->results()->create(['exercise_test_id' => $this->visible->id, 'passed' => true]);
    // Waited in a backlog, then claimed a minute ago: still being graded.
    $backlog = Submission::factory()->for($this->exercise)->create([
        'status' => SubmissionStatus::Running, 'created_at' => $queuedTooLong, 'started_at' => now()->subMinute(),
    ]);
    $recent = Submission::factory()->for($this->exercise)->create(['status' => SubmissionStatus::Queued]);
    $graded = Submission::factory()->for($this->exercise)->create(['status' => SubmissionStatus::Passed, 'created_at' => $queuedTooLong]);
    app(CurrentOrganization::class)->forget();
    $elsewhere = Submission::factory()->create(['status' => SubmissionStatus::Queued, 'created_at' => $queuedTooLong]);

    $this->artisan('submissions:expire-stale')->assertSuccessful();

    $fresh = fn (Submission $submission) => Submission::withoutGlobalScopes()->find($submission->id);
    expect($fresh($queued)->status)->toBe(SubmissionStatus::Error)
        ->and($fresh($elsewhere)->status)->toBe(SubmissionStatus::Error)
        ->and($fresh($died))->status->toBe(SubmissionStatus::Error)->tests_passed->toBe(0)
        ->and($died->results()->count())->toBe(0)
        ->and($fresh($backlog)->status)->toBe(SubmissionStatus::Running)
        ->and($fresh($recent)->status)->toBe(SubmissionStatus::Queued)
        ->and($fresh($graded)->status)->toBe(SubmissionStatus::Passed);
});

it('runs the stale submissions check every minute', function () {
    $event = collect(app(Schedule::class)->events())
        ->first(fn ($event) => str_contains($event->command ?? '', 'submissions:expire-stale'));

    expect($event)->not->toBeNull()->and($event->expression)->toBe('* * * * *');
});
