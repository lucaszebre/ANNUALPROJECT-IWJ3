<?php

namespace App\Jobs;

use App\Enums\CompletionSource;
use App\Enums\JobQueue;
use App\Enums\SubmissionStatus;
use App\Jobs\Middleware\InOrganization;
use App\Models\Submission;
use App\Sandbox\SandboxRunner;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Grades a submission: runs the code once per test case in the sandbox, with the test's
 * stdin, and compares stdout with the expected output. One container per test, so a test
 * cannot leave anything behind for the next one.
 */
class RunSubmission implements ShouldQueue
{
    use Queueable;

    /** Running untrusted code twice is not worth it: a failure is reported to the student. */
    public int $tries = 1;

    /** Must stay below the retry_after (90 s) of the database connection. */
    public int $timeout = 85;

    public bool $failOnTimeout = true;

    /** Time all the tests may use: leaves room under $timeout for the database writes. */
    public const BUDGET_MS = 75_000;

    public function __construct(public Submission $submission)
    {
        $this->onConnection(JobQueue::Sandbox->connection());
        $this->onQueue(JobQueue::Sandbox->value);
    }

    /**
     * Grades in the submission's organization, so its queries and new rows stay in it.
     *
     * @return list<object>
     */
    public function middleware(): array
    {
        return [new InOrganization($this->submission->organization_id)];
    }

    public function handle(SandboxRunner $runner): void
    {
        $submission = $this->submission;

        // At-least-once delivery: a graded submission is left alone.
        if (in_array($submission->status, [SubmissionStatus::Passed, SubmissionStatus::Failed, SubmissionStatus::Error], true)) {
            return;
        }

        $exercise = $submission->exercise;
        $tests = $exercise->tests;

        $submission->results()->delete();
        $submission->update([
            'status' => SubmissionStatus::Running,
            'tests_passed' => 0,
            'tests_total' => $tests->count(),
        ]);

        $passed = 0;
        $started = hrtime(true);
        $worstCaseMs = $exercise->time_limit_ms + (int) config('sandbox.startup_grace_ms');

        foreach ($tests as $test) {
            $elapsedMs = intdiv(hrtime(true) - $started, 1_000_000);

            // Not enough time left for this test's worst case: count it as timed out instead
            // of letting the worker get killed mid-run.
            if ($elapsedMs + $worstCaseMs > self::BUDGET_MS) {
                $submission->results()->create([
                    'exercise_test_id' => $test->id,
                    'passed' => false,
                    'stderr' => 'Not run: the submission used up its total time.',
                    'timed_out' => true,
                ]);

                continue;
            }

            $run = $runner->run($exercise->language, $submission->code, $test->stdin, $exercise->time_limit_ms, $exercise->memory_limit_mb);
            $ok = $run->succeeded() && self::normalize($run->stdout) === self::normalize($test->expected_stdout);

            $submission->results()->create([
                'exercise_test_id' => $test->id,
                'passed' => $ok,
                'actual_stdout' => $run->stdout,
                'stderr' => $run->stderr,
                'duration_ms' => $run->durationMs,
                'timed_out' => $run->timedOut,
            ]);

            $passed += (int) $ok;
        }

        $allPassed = $tests->isNotEmpty() && $passed === $tests->count();

        DB::transaction(function () use ($submission, $exercise, $passed, $allPassed): void {
            $submission->update([
                'status' => $allPassed ? SubmissionStatus::Passed : SubmissionStatus::Failed,
                'tests_passed' => $passed,
                'finished_at' => now(),
            ]);

            // Passing every test validates the lesson. A lesson already completed keeps its
            // first completion (date and source). A teacher's reference run validates nothing.
            if ($allPassed && ! $submission->is_reference) {
                DB::table('lesson_completions')->insertOrIgnore([
                    'user_id' => $submission->user_id,
                    'lesson_id' => $exercise->lesson_id,
                    'source' => CompletionSource::Exercise->value,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        });
    }

    /**
     * The sandbox broke (or the job timed out): the student sees an error, not a failed test.
     */
    public function failed(?Throwable $exception): void
    {
        // A redelivered job must not turn a graded submission into an error.
        Submission::whereKey($this->submission->getKey())
            ->whereNotIn('status', [SubmissionStatus::Passed, SubmissionStatus::Failed])
            ->update(['status' => SubmissionStatus::Error, 'finished_at' => now()]);
    }

    /**
     * Ignores Windows line endings and trailing spaces/newlines, which students cannot see.
     */
    public static function normalize(string $output): string
    {
        $lines = explode("\n", str_replace("\r\n", "\n", $output));

        return rtrim(implode("\n", array_map(rtrim(...), $lines)));
    }
}
