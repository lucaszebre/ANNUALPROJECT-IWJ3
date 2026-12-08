<?php

namespace App\Livewire\Lessons;

use App\Enums\CommentStatus;
use App\Models\Comment;
use App\Models\CommentReport;
use App\Models\Lesson;
use App\Models\User;
use App\Support\CommentContentFilter;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithPagination;

class LessonComments extends Component
{
    use WithPagination;

    #[Locked]
    public string $lessonId;

    public string $body = '';

    public string $replyBody = '';

    public ?string $replyingTo = null;

    public function mount(Lesson $lesson): void
    {
        Gate::authorize('view', $lesson);
        $this->lessonId = $lesson->id;
    }

    public function postComment(CommentContentFilter $filter): void
    {
        $lesson = $this->lesson();
        Gate::authorize('create', [Comment::class, $lesson]);
        $validated = $this->validate([
            'body' => ['required', 'string', 'max:5000'],
        ]);
        $this->enforceRateLimit('body');

        $flagged = $filter->isFlagged($validated['body'], config('comments.banned_words', []));
        $lesson->comments()->create([
            'user_id' => $this->user()->id,
            'body' => $validated['body'],
            'status' => $flagged ? CommentStatus::Hidden : CommentStatus::Visible,
        ]);

        $this->body = '';
        $this->resetPage();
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

        $this->dispatch('toast', type: 'success', message: 'Commentaire supprimé.');
    }

    public function report(string $commentId): void
    {
        $comment = $this->findComment($commentId);
        Gate::authorize('report', $comment);

        $report = CommentReport::query()->firstOrCreate(
            [
                'comment_id' => $comment->id,
                'user_id' => $this->user()->id,
            ],
            [
                'organization_id' => $comment->organization_id,
                'reason' => 'spam',
            ],
        );

        if (! $report->wasRecentlyCreated) {
            throw ValidationException::withMessages([
                'report' => 'Vous avez déjà signalé ce commentaire.',
            ]);
        }

        $this->dispatch('toast', type: 'success', message: 'Commentaire signalé.');
    }

    public function render(): View
    {
        $lesson = $this->lesson();
        Gate::authorize('view', $lesson);

        $comments = Comment::query()
            ->where('lesson_id', $lesson->id)
            ->whereNull('parent_id')
            ->where('status', CommentStatus::Visible)
            ->withTrashed()
            ->with([
                'user',
                'replies' => fn (HasMany $query) => $query
                    ->where('status', CommentStatus::Visible)
                    ->with('user')
                    ->orderBy('created_at'),
            ])
            ->orderByDesc('created_at')
            ->paginate(10);

        return view('livewire.lessons.lesson-comments', [
            'lesson' => $lesson,
            'comments' => $comments,
        ]);
    }

    private function lesson(): Lesson
    {
        return Lesson::query()->findOrFail($this->lessonId);
    }

    private function findComment(string $commentId): Comment
    {
        return Comment::query()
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

    private function user(): User
    {
        /** @var User $user */
        $user = auth()->user();

        return $user;
    }
}
