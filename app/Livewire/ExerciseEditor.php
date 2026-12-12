<?php

namespace App\Livewire;

use App\Actions\Exercises\QueueSubmission;
use App\Models\Exercise;
use App\Models\Lesson;
use App\Models\Submission;
use App\Models\User;
use Closure;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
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

    public function submit(QueueSubmission $queue): void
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

        /** @var User $user */
        $user = Auth::user();
        $submission = $queue->handle($this->exercise, $user, $this->code);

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
            ->where('is_reference', false)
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
            // A teacher's runs of the reference solution belong to the exercise form.
            ->where('is_reference', false)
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
