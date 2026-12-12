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

            // Any pending run of this user on this exercise, also from another tab.
            $pending = Submission::query()
                ->where('exercise_id', $exercise->id)
                ->where('user_id', $user->id)
                ->where('is_reference', $reference)
                ->whereIn('status', [SubmissionStatus::Queued, SubmissionStatus::Running])
                ->exists();

            if ($pending) {
                throw ValidationException::withMessages(['code' => __('Wait for the previous run to finish.')]);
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

            return $submission;
        });
    }
}
