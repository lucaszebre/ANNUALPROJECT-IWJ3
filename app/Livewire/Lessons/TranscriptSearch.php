<?php

namespace App\Livewire\Lessons;

use App\Enums\TranscriptStatus;
use App\Models\Lesson;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Component;

class TranscriptSearch extends Component
{
    private const PAGE_SIZE = 100;

    private const SEARCH_LIMIT = 20;

    #[Locked]
    public string $lessonId;

    public string $search = '';

    public int $visibleSegments = self::PAGE_SIZE;

    public function mount(Lesson $lesson): void
    {
        Gate::authorize('view', $lesson);

        $this->lessonId = $lesson->id;
    }

    public function updatedSearch(): void
    {
        $this->visibleSegments = self::PAGE_SIZE;
    }

    public function loadMore(): void
    {
        $this->visibleSegments += self::PAGE_SIZE;
    }

    public function render(): View
    {
        auth()->user()?->loadMissing('memberships');

        $lesson = Lesson::query()
            ->with(['course', 'video'])
            ->findOrFail($this->lessonId);

        Gate::authorize('view', $lesson);

        $segments = collect();
        $hasMoreSegments = false;
        $totalSegments = 0;

        if ($lesson->video && $lesson->video->transcript_status === TranscriptStatus::Ready) {
            $query = $lesson->video->transcriptSegments();

            if (filled(trim($this->search))) {
                $segments = $query
                    ->search(trim($this->search))
                    ->limit(self::SEARCH_LIMIT)
                    ->get();
            } else {
                $totalSegments = (clone $query)->count();
                $segments = $query
                    ->limit($this->visibleSegments)
                    ->get();
                $hasMoreSegments = $totalSegments > $segments->count();
            }
        }

        return view('livewire.lessons.transcript-search', [
            'lesson' => $lesson,
            'segments' => $segments,
            'hasMoreSegments' => $hasMoreSegments,
            'totalSegments' => $totalSegments,
        ]);
    }
}
