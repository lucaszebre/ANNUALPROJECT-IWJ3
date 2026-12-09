<?php

namespace App\Livewire\Lessons;

use App\Enums\CommentStatus;
use App\Models\Comment;
use App\Models\Lesson;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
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
        $comment->update(['status' => CommentStatus::Visible]);

        $this->dispatch('toast', type: 'success', message: 'Commentaire rendu visible.');
    }

    public function keepHidden(string $commentId): void
    {
        $comment = $this->findComment($commentId);
        Gate::authorize('moderate', $comment);
        $comment->update(['status' => CommentStatus::Hidden]);

        $this->dispatch('toast', type: 'success', message: 'Commentaire masqué.');
    }

    public function deleteComment(string $commentId): void
    {
        $comment = $this->findComment($commentId);
        Gate::authorize('moderate', $comment);
        $comment->delete();
        $comment->reports()->whereNull('resolved_at')->update(['resolved_at' => now()]);

        $this->dispatch('toast', type: 'success', message: 'Commentaire supprimé et signalements traités.');
    }

    public function resolveReports(string $commentId): void
    {
        $comment = $this->findComment($commentId);
        Gate::authorize('moderate', $comment);
        $comment->reports()->whereNull('resolved_at')->update(['resolved_at' => now()]);

        $this->dispatch('toast', type: 'success', message: 'Signalements traités.');
    }

    public function render(): View
    {
        $lesson = $this->lesson();
        Gate::authorize('moderateLesson', [Comment::class, $lesson]);

        $comments = Comment::query()
            ->where('lesson_id', $lesson->id)
            ->where(function (Builder $query): void {
                $query->where('status', CommentStatus::Hidden)
                    ->orWhereHas('reports', fn (Builder $reports) => $reports->whereNull('resolved_at'));
            })
            ->with(['user', 'reports.user'])
            ->orderByDesc('created_at')
            ->paginate(10, pageName: 'moderationPage');

        return view('livewire.lessons.comment-moderation', [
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
}
