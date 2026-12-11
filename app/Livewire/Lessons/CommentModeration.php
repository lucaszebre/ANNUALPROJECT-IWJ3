<?php

namespace App\Livewire\Lessons;

use App\Enums\CommentStatus;
use App\Models\Comment;
use App\Models\Lesson;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;
use Livewire\WithPagination;

class CommentModeration extends Component
{
    use WithPagination;

    #[Locked]
    public string $lessonId;

    public function mount(Lesson $lesson): void
    {
        Gate::authorize('moderateLesson', [Comment::class, $lesson]);
        $this->lessonId = $lesson->id;
    }

    public function approve(string $commentId): void
    {
        $comment = $this->findComment($commentId);
        Gate::authorize('moderate', $comment);
        $comment->update(['status' => CommentStatus::Visible, 'moderation_reviewed_at' => now()]);
        $this->resolveOpenReports($comment);
        $this->dispatch('comments-updated');

        $this->dispatch('toast', type: 'success', message: 'Commentaire rendu visible.');
    }

    public function keepHidden(string $commentId): void
    {
        $comment = $this->findComment($commentId);
        Gate::authorize('moderate', $comment);
        $comment->update(['status' => CommentStatus::Hidden, 'moderation_reviewed_at' => now()]);
        $this->resolveOpenReports($comment);
        $this->dispatch('comments-updated');

        $this->dispatch('toast', type: 'success', message: 'Commentaire masqué.');
    }

    public function deleteComment(string $commentId): void
    {
        $comment = $this->findComment($commentId);
        Gate::authorize('moderate', $comment);
        $comment->delete();
        $this->resolveOpenReports($comment);
        $this->dispatch('comments-updated');

        $this->dispatch('toast', type: 'success', message: 'Commentaire supprimé et signalements traités.');
    }

    public function ignoreReports(string $commentId): void
    {
        $comment = $this->findComment($commentId);
        Gate::authorize('moderate', $comment);
        $this->resolveOpenReports($comment);
        $this->dispatch('comments-updated');

        $this->dispatch('toast', type: 'success', message: 'Signalements ignorés.');
    }

    #[On('comments-updated')]
    public function refreshModeration(): void
    {
        // Re-render only; keep the current page.
    }

    public function render(): View
    {
        auth()->user()?->loadMissing('memberships');
        $lesson = $this->lesson();
        Gate::authorize('moderateLesson', [Comment::class, $lesson]);

        $comments = Comment::query()
            ->where('lesson_id', $lesson->id)
            ->where(function (Builder $query): void {
                $query->where(function (Builder $hidden): void {
                    $hidden->where('status', CommentStatus::Hidden)
                        ->whereNull('moderation_reviewed_at');
                })->orWhereHas('reports', fn (Builder $reports) => $reports->whereNull('resolved_at'));
            })
            ->with(['user', 'reports.user', 'lesson.course'])
            ->orderByDesc('created_at')
            ->paginate(10, pageName: 'moderationPage');

        return view('livewire.lessons.comment-moderation', [
            'comments' => $comments,
        ]);
    }

    private function resolveOpenReports(Comment $comment): void
    {
        $comment->reports()->whereNull('resolved_at')->update(['resolved_at' => now()]);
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
}
