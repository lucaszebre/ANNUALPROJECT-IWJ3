<?php

namespace App\Actions\Exercises;

use App\Enums\SubmissionStatus;
use App\Jobs\RunSubmission;
use App\Models\Exercise;
use App\Models\Organization;
use App\Models\Submission;
use App\Models\User;
use App\Support\CodeRunQuota;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

/**
 * Creates a submission and queues its grading: a student's code (ExerciseEditor) or a teacher's
 * reference solution (ExerciseForm). Both count in the organisation's monthly code runs.
 */
class QueueSubmission
{
    public function __construct(private CodeRunQuota $quota) {}

    public function handle(Exercise $exercise, User $user, string $code, bool $reference = false): Submission
    {
        return DB::transaction(function () use ($exercise, $user, $code, $reference): Submission {
            // Serialises the submissions of an organisation, so the quota and the "one run at a
            // time" rule cannot both be passed by two requests at once.
            /** @var Organization $organization */
            $organization = Organization::query()->whereKey($exercise->organization_id)->lockForUpdate()->firstOrFail();

            // Any pending run of this user on this exercise, also from another tab. A run nobody
            // finished in time no longer blocks them (Submission::pending).
            $pending = Submission::query()
                ->where('exercise_id', $exercise->id)
                ->where('user_id', $user->id)
                ->where('is_reference', $reference)
                ->pending()
                ->exists();

            if ($pending) {
                throw ValidationException::withMessages(['code' => __('Wait for the previous run to finish.')]);
            }

            // A few runs a minute per user: the "one run at a time" rule alone would let one
            // student resubmit as soon as each run ends and use up the organisation's quota.
            // Checked under the organisation lock, so two submits at once cannot both pass.
            $rateKey = 'code-runs:'.$user->id;
            if (RateLimiter::tooManyAttempts($rateKey, (int) config('sandbox.runs_per_minute'))) {
                throw ValidationException::withMessages(['code' => __('Too many runs. Try again in :seconds s.', [
                    'seconds' => RateLimiter::availableIn($rateKey),
                ])]);
            }

            if ($this->quota->isExhausted($organization)) {
                throw ValidationException::withMessages(['code' => __('Your organisation has used all its code runs for this month.')]);
            }

            $submission = Submission::create([
                'organization_id' => $exercise->organization_id,
                'exercise_id' => $exercise->id,
                'user_id' => $user->id,
                'code' => $code,
                'is_reference' => $reference,
                'status' => SubmissionStatus::Queued,
            ]);

            // Queued once the transaction commits (after_commit), so the worker finds the row.
            RunSubmission::dispatch($submission);
            RateLimiter::hit($rateKey, 60);

            return $submission;
        });
    }
}
