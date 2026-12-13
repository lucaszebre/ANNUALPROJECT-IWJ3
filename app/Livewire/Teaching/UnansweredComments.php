<?php

namespace App\Livewire\Teaching;

use App\Enums\CommentStatus;
use App\Models\Comment;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Livewire\Component;
use Livewire\WithPagination;

class UnansweredComments extends Component
{
    use WithPagination;

    public function mount(): void
    {
        Gate::authorize('viewUnansweredInbox', Comment::class);
    }

    public function render(): View
    {
        Gate::authorize('viewUnansweredInbox', Comment::class);

        /** @var User $user */
        $user = auth()->user();

        $comments = Comment::query()
            ->whereNull('parent_id')
            ->where('status', CommentStatus::Visible)
            ->whereDoesntHave('replies', fn (Builder $replies) => $replies
                ->where('status', CommentStatus::Visible))
            ->whereHas('lesson.course', fn (Builder $courses) => $courses
                ->where('owner_id', $user->id))
            ->with(['user', 'lesson.course'])
            ->orderByDesc('created_at')
            ->paginate(10);

        return view('livewire.teaching.unanswered-comments', [
            'comments' => $comments,
        ]);
    }
}
