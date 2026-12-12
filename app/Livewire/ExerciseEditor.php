<?php

namespace App\Livewire;

use App\Enums\SubmissionStatus;
use App\Jobs\RunSubmission;
use App\Models\Exercise;
use App\Models\Lesson;
use App\Models\Organization;
use App\Models\Submission;
use App\Support\CodeRunQuota;
use Closure;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * The exercise of a lesson, student side: a CodeMirror editor, the submit button, the results of
 * the last run (refreshed with wire:poll while it is graded, no WebSocket) and the history.
 * Embedded in the lesson page: <livewire:exercise-editor :exercise="$lesson->exercise" />.
 *
 * Hidden tests: only their name and pass/fail reach the browser, never their input, expected
 * output, or what the student's code printed for them.
 *
 * @property-read Submission|null $current
 * @property-read Collection<int, Submission> $history
 */
class ExerciseEditor extends Component
{
    #[Locked]
    public Exercise $exercise;

    public string $code = '';

    #[Locked]
    public ?string $submissionId = null;

    public function mount(Exercise $exercise): void
    {
        Gate::authorize('view', $exercise->lesson);

        $this->exercise = $exercise;
        $last = $this->history->first();
        $this->submissionId = $last?->id;
        $this->code = $last->code ?? (string) $exercise->starter_code;
    }

    public function submit(CodeRunQuota $quota): void
    {
        Gate::authorize('view', $this->exercise->lesson);

        $maxBytes = config('sandbox.max_code_bytes');

        $this->validate([
            'code' => ['required', 'string', function (string $attribute, string $value, Closure $fail) use ($maxBytes): void {
                // The sandbox limit is in bytes (the code travels in an env var), not characters.
                if (strlen($value) > $maxBytes) {
                    $fail(__('Your code is too long (:max KB at most).', ['max' => intdiv($maxBytes, 1024)]));
                }
            }],
        ]);

        /** @var Organization $organization */
        $organization = $this->exercise->organization;

        $submission = DB::transaction(function () use ($organization, $quota) {
            // Serialises the submissions of an organisation, so the quota and the "one run at a
            // time" rule cannot both be passed by two requests at once.
            Organization::query()->whereKey($organization->id)->lockForUpdate()->first();

            // Any pending run of this student on this exercise, also from another tab. A run
            // nobody picked up for too long no longer blocks them (Submission::pending).
            $pending = Submission::query()
                ->where('exercise_id', $this->exercise->id)
                ->where('user_id', Auth::id())
                ->pending()
                ->exists();

            if ($pending) {
                throw ValidationException::withMessages(['code' => __('Wait for the previous run to finish.')]);
            }

            // A few runs a minute per student: the "one run at a time" rule alone would let one
            // student resubmit as soon as each run ends and use up the organisation's quota.
            // Checked under the organisation lock, so two submits at once cannot both pass.
            $rateKey = 'code-runs:'.Auth::id();
            if (RateLimiter::tooManyAttempts($rateKey, (int) config('sandbox.runs_per_minute'))) {
                throw ValidationException::withMessages(['code' => __('Too many runs. Try again in :seconds s.', [
                    'seconds' => RateLimiter::availableIn($rateKey),
                ])]);
            }

            if ($quota->isExhausted($organization)) {
                throw ValidationException::withMessages(['code' => __('Your organisation has used all its code runs for this month.')]);
            }

            $submission = Submission::create([
                'organization_id' => $this->exercise->organization_id,
                'exercise_id' => $this->exercise->id,
                'user_id' => Auth::id(),
                'code' => $this->code,
                'status' => SubmissionStatus::Queued,
            ]);

            // Queued once the transaction commits (after_commit), so the worker finds the row.
            RunSubmission::dispatch($submission);
            RateLimiter::hit($rateKey, 60);

            return $submission;
        });

        $this->submissionId = $submission->id;
        unset($this->current, $this->history);
    }

    /**
     * Puts the code of an earlier submission back in the editor.
     */
    public function restore(string $submissionId): void
    {
        $submission = $this->history->firstWhere('id', $submissionId);
        abort_if($submission === null, 404);

        $this->code = $submission->code;
        $this->dispatch('exercise-code-restored', code: $submission->code);
    }

    /**
     * The submission shown with its results: the last one of this student.
     */
    #[Computed]
    public function current(): ?Submission
    {
        if ($this->submissionId === null) {
            return null;
        }

        return Submission::query()
            ->whereKey($this->submissionId)
            ->where('user_id', Auth::id())
            ->with('results.exerciseTest')
            ->first();
    }

    /**
     * @return Collection<int, Submission>
     */
    #[Computed]
    public function history(): Collection
    {
        return Submission::query()
            ->where('exercise_id', $this->exercise->id)
            ->where('user_id', Auth::id())
            ->latest()
            ->limit(10)
            ->get();
    }

    public function render(): View
    {
        /** @var Lesson $lesson */
        $lesson = $this->exercise->lesson;

        return view('livewire.exercise-editor', [
            'lesson' => $lesson,
            'tests' => $this->exercise->tests,
        ]);
    }
}
