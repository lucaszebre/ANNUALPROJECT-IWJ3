<?php

namespace App\Livewire\Lessons;

use App\Enums\CommentStatus;
use App\Models\Comment;
use App\Models\CommentReport;
use App\Models\Lesson;
use App\Models\User;
use App\Support\CommentContentFilter;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;
use Livewire\WithPagination;

class LessonComments extends Component
{
    use WithPagination;

    #[Locked]
    public string $lessonId;

    public string $body = '';

    public ?int $timecodeSeconds = null;

    public string $replyBody = '';

    public ?string $replyingTo = null;

    public ?string $reportingCommentId = null;

    public string $reportReason = '';

    public string $reportDetails = '';

    public function mount(Lesson $lesson): void
    {
        Gate::authorize('view', $lesson);
        $this->lessonId = $lesson->id;

        $targetId = request()->query('comment');

        if (! is_string($targetId) || ! Str::isUuid($targetId)) {
            return;
        }

        $target = Comment::query()
            ->where('lesson_id', $lesson->id)
            ->whereNull('parent_id')
            ->where('status', CommentStatus::Visible)
            ->whereKey($targetId)
            ->first();

        if ($target !== null) {
            $preceding = $this->commentsQuery($lesson)
                ->where(function (Builder $query) use ($target): void {
                    $query->where('created_at', '>', $target->created_at)
                        ->orWhere(function (Builder $sameTimestamp) use ($target): void {
                            $sameTimestamp->where('created_at', $target->created_at)
                                ->where('id', '>', $target->id);
                        });
                })
                ->count();

            $this->setPage(intdiv($preceding, 10) + 1);
        }
    }

    public function postComment(CommentContentFilter $filter): void
    {
        auth()->user()?->loadMissing('memberships');
        $lesson = $this->lesson();
        Gate::authorize('create', [Comment::class, $lesson]);
        $validated = $this->validate([
            'body' => ['required', 'string', 'max:5000'],
            'timecodeSeconds' => ['nullable', 'integer', 'min:0'],
        ]);
        $this->validateTimecode($lesson, $validated['timecodeSeconds']);
        $this->enforceRateLimit('body');

        $flagged = $filter->isFlagged($validated['body'], config('comments.banned_words', []));
        $lesson->comments()->create([
            'user_id' => $this->user()->id,
            'body' => $validated['body'],
            'timecode_seconds' => $validated['timecodeSeconds'],
            'status' => $flagged ? CommentStatus::Hidden : CommentStatus::Visible,
        ]);

        $this->body = '';
        $this->timecodeSeconds = null;
        $this->resetPage();

        if (! $flagged && $validated['timecodeSeconds'] !== null) {
            $this->dispatch('comment-marker-added', seconds: $validated['timecodeSeconds']);
        }

        $this->dispatch('comments-updated');
        $this->dispatch('toast', type: 'success', message: $flagged
            ? 'Commentaire envoyé pour modération.'
            : 'Commentaire publié.');
    }

    public function reply(string $commentId, CommentContentFilter $filter): void
    {
        $comment = $this->findComment($commentId);
        Gate::authorize('reply', $comment);
        $validated = $this->validate([
            'replyBody' => ['required', 'string', 'max:5000'],
        ]);
        $this->enforceRateLimit('replyBody');

        $flagged = $filter->isFlagged($validated['replyBody'], config('comments.banned_words', []));
        $comment->replies()->create([
            'organization_id' => $comment->organization_id,
            'lesson_id' => $comment->lesson_id,
            'user_id' => $this->user()->id,
            'body' => $validated['replyBody'],
            'status' => $flagged ? CommentStatus::Hidden : CommentStatus::Visible,
        ]);

        $this->replyBody = '';
        $this->replyingTo = null;
        $this->dispatch('comments-updated');
        $this->dispatch('toast', type: 'success', message: $flagged
            ? 'Réponse envoyée pour modération.'
            : 'Réponse publiée.');
    }

    public function startReply(string $commentId): void
    {
        $comment = $this->findComment($commentId);
        Gate::authorize('reply', $comment);
        $this->replyingTo = $comment->id;
        $this->replyBody = '';
    }

    public function deleteComment(string $commentId): void
    {
        $comment = $this->findComment($commentId);
        Gate::authorize('delete', $comment);
        $comment->delete();
        $this->dispatch('comments-updated');

        $this->dispatch('toast', type: 'success', message: 'Commentaire supprimé.');
    }

    public function startReport(string $commentId): void
    {
        $comment = $this->findComment($commentId);
        Gate::authorize('report', $comment);

        $this->reportingCommentId = $comment->id;
        $this->reportReason = '';
        $this->reportDetails = '';
        $this->resetValidation(['reportReason', 'reportDetails', 'report']);
    }

    public function cancelReport(): void
    {
        $this->resetReportForm();
    }

    public function report(): void
    {
        $validated = $this->validate([
            'reportingCommentId' => ['required', 'uuid'],
            'reportReason' => ['required', Rule::in(array_keys(config('comments.report_reasons')))],
            'reportDetails' => ['nullable', 'string', 'max:500'],
        ]);
        $comment = $this->findComment($validated['reportingCommentId']);
        Gate::authorize('report', $comment);

        $report = CommentReport::query()->firstOrCreate(
            [
                'comment_id' => $comment->id,
                'user_id' => $this->user()->id,
            ],
            [
                'organization_id' => $comment->organization_id,
                'reason' => $validated['reportReason'],
                'details' => $validated['reportReason'] === 'other' ? ($validated['reportDetails'] ?: null) : null,
            ],
        );

        if (! $report->wasRecentlyCreated) {
            throw ValidationException::withMessages([
                'report' => 'Vous avez déjà signalé ce commentaire.',
            ]);
        }

        $this->resetReportForm();
        $this->dispatch('comments-updated');
        $this->dispatch('toast', type: 'success', message: 'Commentaire signalé.');
    }

    #[On('comments-updated')]
    public function refreshComments(): void
    {
        // Re-render only; keep the current page.
    }

    public function render(): View
    {
        auth()->user()?->loadMissing('memberships');
        $lesson = $this->lesson();
        Gate::authorize('view', $lesson);

        $comments = $this->commentsQuery($lesson)
            ->with([
                'user',
                'lesson.course',
                'replies' => fn (HasMany $query) => $query
                    ->where('status', CommentStatus::Visible)
                    ->with(['user', 'lesson.course'])
                    ->orderBy('created_at'),
            ])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(10);

        return view('livewire.lessons.lesson-comments', [
            'lesson' => $lesson,
            'comments' => $comments,
        ]);
    }

    /**
     * @return Builder<Comment>
     */
    private function commentsQuery(Lesson $lesson): Builder
    {
        return Comment::query()
            ->withTrashed()
            ->where('lesson_id', $lesson->id)
            ->whereNull('parent_id')
            ->where(function (Builder $query): void {
                $query->where(function (Builder $visible): void {
                    $visible->whereNull('deleted_at')
                        ->where('status', CommentStatus::Visible);
                })->orWhere(function (Builder $deleted): void {
                    $deleted->whereNotNull('deleted_at')
                        ->whereHas('replies', fn (Builder $replies) => $replies
                            ->where('status', CommentStatus::Visible));
                });
            });
    }

    private function validateTimecode(Lesson $lesson, ?int $seconds): void
    {
        if ($seconds === null) {
            return;
        }

        $duration = $lesson->video?->duration_seconds;

        if ($duration === null || $seconds > $duration) {
            throw ValidationException::withMessages([
                'timecodeSeconds' => 'Le timecode doit être compris dans la durée disponible de la vidéo.',
            ]);
        }
    }

    private function lesson(): Lesson
    {
        return Lesson::query()->with('course')->findOrFail($this->lessonId);
    }

    private function findComment(string $commentId): Comment
    {
        auth()->user()?->loadMissing('memberships');

        return Comment::query()
            ->with('lesson.course')
            ->where('lesson_id', $this->lessonId)
            ->whereKey($commentId)
            ->firstOrFail();
    }

    private function enforceRateLimit(string $field): void
    {
        $key = 'lesson-comments:'.$this->lessonId.':'.$this->user()->id;

        if (RateLimiter::tooManyAttempts($key, 5)) {
            throw ValidationException::withMessages([
                $field => 'Trop de commentaires. Veuillez réessayer dans une minute.',
            ]);
        }

        RateLimiter::hit($key, 60);
    }

    private function resetReportForm(): void
    {
        $this->reportingCommentId = null;
        $this->reportReason = '';
        $this->reportDetails = '';
        $this->resetValidation(['reportReason', 'reportDetails', 'report']);
    }

    private function user(): User
    {
        /** @var User $user */
        $user = auth()->user();

        return $user;
    }
}
