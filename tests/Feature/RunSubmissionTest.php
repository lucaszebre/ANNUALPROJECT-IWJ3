<?php

use App\Enums\CodeLanguage;
use App\Enums\SubmissionStatus;
use App\Jobs\Middleware\InOrganization;
use App\Jobs\RunSubmission;
use App\Models\Exercise;
use App\Models\ExerciseTest;
use App\Models\Submission;
use App\Sandbox\SandboxException;
use App\Support\CurrentOrganization;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;

function isDockerRun(PendingProcess $process): bool
{
    return is_array($process->command) && ($process->command[1] ?? null) === 'run';
}

function isDockerKill(PendingProcess $process): bool
{
    return is_array($process->command) && ($process->command[1] ?? null) === 'kill';
}

/**
 * An exercise whose test N sends "N" and expects "N" back.
 */
function sandboxSubmission(int $tests = 2, array $exercise = []): Submission
{
    $exercise = Exercise::factory()->create($exercise + [
        'language' => CodeLanguage::Python,
        'time_limit_ms' => 2000,
        'memory_limit_mb' => 128,
    ]);

    foreach (range(1, $tests) as $i) {
        ExerciseTest::factory()->for($exercise)->create(['position' => $i, 'stdin' => "{$i}\n", 'expected_stdout' => "{$i}\n"]);
    }

    return Submission::factory()->for($exercise)->create(['code' => 'print(input())']);
}

/**
 * Each `docker run` answers with the next fake; `docker kill` always succeeds.
 */
function fakeDockerRuns(array $runs): void
{
    Process::fake(function (PendingProcess $process) use (&$runs) {
        return isDockerRun($process) ? array_shift($runs) : Process::result();
    });
}

it('runs every test in a locked-down container', function () {
    fakeDockerRuns([Process::result("1\n"), Process::result("2\n")]);

    RunSubmission::dispatchSync(sandboxSubmission());

    Process::assertRanTimes(fn (PendingProcess $process) => isDockerRun($process), 2);
    Process::assertRan(function (PendingProcess $process) {
        if (! isDockerRun($process)) {
            return false;
        }

        $command = implode(' ', $process->command);

        return collect([
            '--network none', '--read-only', '--cap-drop ALL', '--security-opt no-new-privileges',
            '--user 65534:65534', '--memory 128m', '--memory-swap 128m', '--pids-limit 64', '--pull never', '--rm',
            '--init', 'SANDBOX_TIMEOUT=2.000',
        ])->every(fn (string $flag) => str_contains($command, $flag))
            && str_contains($command, '/tmp:rw,noexec,nosuid,nodev');
    });
});

it('passes when every output matches, ignoring trailing whitespace', function () {
    fakeDockerRuns([Process::result("1\n"), Process::result("2  \r\n\n")]);
    $submission = sandboxSubmission();

    RunSubmission::dispatchSync($submission);

    $submission->refresh();
    expect($submission->status)->toBe(SubmissionStatus::Passed)
        ->and($submission->tests_passed)->toBe(2)
        ->and($submission->tests_total)->toBe(2)
        ->and($submission->finished_at)->not->toBeNull()
        ->and($submission->results()->where('passed', true)->count())->toBe(2);
});

it('fails when one output is wrong', function () {
    fakeDockerRuns([Process::result("1\n"), Process::result("3\n")]);
    $submission = sandboxSubmission();

    RunSubmission::dispatchSync($submission);

    $submission->refresh();
    $failed = $submission->results()->where('passed', false)->sole();
    expect($submission->status)->toBe(SubmissionStatus::Failed)
        ->and($submission->tests_passed)->toBe(1)
        ->and($failed->actual_stdout)->toBe("3\n");
});

it('fails a test whose program crashes', function () {
    fakeDockerRuns([Process::result('', 'Traceback...', 1)]);
    $submission = sandboxSubmission(tests: 1);

    RunSubmission::dispatchSync($submission);

    expect($submission->refresh()->status)->toBe(SubmissionStatus::Failed)
        ->and($submission->results()->sole()->stderr)->toBe("Traceback...\n");
});

it('kills the container when the time limit is exceeded', function () {
    config(['sandbox.startup_grace_ms' => 0]);
    fakeDockerRuns([Process::describe()->iterations(100)]);
    $submission = sandboxSubmission(tests: 1, exercise: ['time_limit_ms' => 1]);

    RunSubmission::dispatchSync($submission);

    Process::assertRan(fn (PendingProcess $process) => isDockerKill($process));
    expect($submission->refresh()->status)->toBe(SubmissionStatus::Failed)
        ->and($submission->results()->sole()->timed_out)->toBeTrue();
});

it('kills the container and cuts the output when it is too long', function () {
    config(['sandbox.output_limit_bytes' => 10]);
    fakeDockerRuns([Process::describe()->output(str_repeat('x', 100))->iterations(3)]);
    $submission = sandboxSubmission(tests: 1);

    RunSubmission::dispatchSync($submission);

    Process::assertRan(fn (PendingProcess $process) => isDockerKill($process));
    $result = $submission->results()->sole();
    expect($result->passed)->toBeFalse()
        ->and($result->actual_stdout)->toBe(str_repeat('x', 10));
});

it('marks the submission as an error when Docker fails', function (int $exitCode, string $stderr) {
    fakeDockerRuns([Process::result('', $stderr, $exitCode)]);
    $submission = sandboxSubmission(tests: 1);

    expect(fn () => RunSubmission::dispatchSync($submission))->toThrow(SandboxException::class);
    expect($submission->refresh()->status)->toBe(SubmissionStatus::Error)
        ->and($submission->results()->count())->toBe(0);
})->with([
    'daemon error' => [125, 'docker: Error response from daemon: No such image'],
    'command cannot run' => [126, 'exec /usr/local/bin/run: permission denied'],
    'command not found' => [127, 'sh: exec: line 0: docker: not found'],
]);

it('drops the results of the tests run before Docker failed, and logs the failure', function () {
    Log::spy();
    fakeDockerRuns([Process::result("1\n"), Process::result('', 'sh: exec: line 0: docker: not found', 127)]);
    $submission = sandboxSubmission(tests: 2);

    expect(fn () => RunSubmission::dispatchSync($submission))->toThrow(SandboxException::class);

    expect($submission->refresh())
        ->status->toBe(SubmissionStatus::Error)
        ->tests_passed->toBe(0)
        ->and($submission->results()->count())->toBe(0);
    Log::shouldHaveReceived('warning')->withArgs(
        fn (string $message, array $context) => $message === 'Sandbox run failed' && $context['submission_id'] === $submission->id,
    );
});

it('does not grade a run another worker already claimed', function () {
    Process::fake();
    $submission = sandboxSubmission();
    $submission->update(['status' => SubmissionStatus::Running, 'started_at' => now()]);

    RunSubmission::dispatchSync($submission);

    Process::assertNothingRan();
    expect($submission->refresh()->status)->toBe(SubmissionStatus::Running);
});

it('does not grade a queued run past the cutoff, even before it is marked as an error', function () {
    Process::fake();
    $submission = sandboxSubmission();
    $submission->forceFill(['created_at' => now()->subMinutes(config('sandbox.stale_after_minutes') + 1)])->save();

    RunSubmission::dispatchSync($submission);

    Process::assertNothingRan();
    expect($submission->refresh())->status->toBe(SubmissionStatus::Queued)->started_at->toBeNull();
});

it('leaves a run given up while it was graded as an error, with no results', function () {
    $submission = sandboxSubmission(tests: 1);
    // submissions:expire-stale gives the run up while the container is running.
    Process::fake(function (PendingProcess $process) use ($submission) {
        if (isDockerRun($process)) {
            Submission::giveUp(Submission::withoutGlobalScopes()->whereKey($submission->id));

            return Process::result("1\n");
        }

        return Process::result();
    });

    RunSubmission::dispatchSync($submission);

    expect($submission->refresh())
        ->status->toBe(SubmissionStatus::Error)
        ->started_at->not->toBeNull()
        ->and($submission->results()->count())->toBe(0);
});

it('leaves an already graded submission alone', function () {
    Process::fake();
    $submission = sandboxSubmission();
    $submission->update(['status' => SubmissionStatus::Passed]);

    RunSubmission::dispatchSync($submission);

    Process::assertNothingRan();
});

it('stores outputs PostgreSQL accepts', function () {
    fakeDockerRuns([Process::result("a\0b\xff\n")]);
    $submission = sandboxSubmission(tests: 1);

    RunSubmission::dispatchSync($submission);

    expect(mb_check_encoding($submission->results()->sole()->actual_stdout, 'UTF-8'))->toBeTrue();
});

it('does not overwrite a graded submission when the job fails late', function () {
    $submission = sandboxSubmission(tests: 1);
    $submission->update(['status' => SubmissionStatus::Passed]);

    $submission->results()->create(['exercise_test_id' => $submission->exercise->tests()->value('id'), 'passed' => true]);

    (new RunSubmission($submission))->failed(new RuntimeException('redelivered'));

    expect($submission->refresh()->status)->toBe(SubmissionStatus::Passed)
        ->and($submission->results()->count())->toBe(1);
});

it('marks a program killed at its limit inside the container as timed out', function () {
    fakeDockerRuns([Process::result('', '', 137)]);
    $submission = sandboxSubmission(tests: 1, exercise: ['time_limit_ms' => 0]);

    RunSubmission::dispatchSync($submission);

    expect($submission->results()->sole()->timed_out)->toBeTrue();
});

it('does not start tests that cannot fit in the job time', function () {
    Process::fake();
    $submission = sandboxSubmission(tests: 2, exercise: ['time_limit_ms' => 80_000]);

    RunSubmission::dispatchSync($submission);

    Process::assertNothingRan();
    expect($submission->refresh()->status)->toBe(SubmissionStatus::Failed)
        ->and($submission->results()->where('timed_out', true)->count())->toBe(2);
});

it('runs in the organisation of its submission', function () {
    $submission = sandboxSubmission();

    expect((new RunSubmission($submission))->middleware())
        ->toEqual([new InOrganization($submission->organization_id)]);
});

it('grades the submission inside its organisation', function () {
    $seen = null;
    Process::fake(function (PendingProcess $process) use (&$seen) {
        $seen = app(CurrentOrganization::class)->id();

        return Process::result("1\n");
    });
    $submission = sandboxSubmission(tests: 1);

    RunSubmission::dispatchSync($submission);

    expect($seen)->toBe($submission->organization_id)
        ->and(app(CurrentOrganization::class)->id())->toBeNull();
});
