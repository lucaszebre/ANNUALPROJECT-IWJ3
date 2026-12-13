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

    private const MAX_VISIBLE_SEGMENTS = 1000;

    private const MAX_SEARCH_LENGTH = 120;

    #[Locked]
    public string $lessonId;

    public string $search = '';

    #[Locked]
    public int $visibleSegments = self::PAGE_SIZE;

    public function mount(Lesson $lesson): void
    {
        Gate::authorize('view', $lesson);

        $this->lessonId = $lesson->id;
    }

    public function updatedSearch(): void
    {
        $this->search = mb_substr($this->search, 0, self::MAX_SEARCH_LENGTH);
        $this->visibleSegments = self::PAGE_SIZE;
    }

    public function loadMore(): void
    {
        $this->visibleSegments = min(
            $this->visibleSegments + self::PAGE_SIZE,
            self::MAX_VISIBLE_SEGMENTS,
        );
    }

    public function render(): View
    {
        auth()->user()?->loadMissing('memberships');

        $lesson = Lesson::query()
            ->with(['course', 'video'])
            ->findOrFail($this->lessonId);

        Gate::authorize('view', $lesson);

        $term = trim(mb_substr($this->search, 0, self::MAX_SEARCH_LENGTH));
        $visibleSegments = min(max($this->visibleSegments, self::PAGE_SIZE), self::MAX_VISIBLE_SEGMENTS);
        $segments = collect();
        $hasMoreSegments = false;
        $totalSegments = 0;

        if ($lesson->video && $lesson->video->transcript_status === TranscriptStatus::Ready) {
            $query = $lesson->video->transcriptSegments();

            if ($term !== '') {
                $segments = $query
                    ->search($term)
                    ->limit(self::SEARCH_LIMIT)
                    ->get();
            } else {
                $totalSegments = (clone $query)->count();
                $segments = $query
                    ->limit($visibleSegments)
                    ->get();
                $hasMoreSegments = $totalSegments > $segments->count()
                    && $visibleSegments < self::MAX_VISIBLE_SEGMENTS;
            }
        }

        return view('livewire.lessons.transcript-search', [
            'lesson' => $lesson,
            'segments' => $segments,
            'hasMoreSegments' => $hasMoreSegments,
            'totalSegments' => $totalSegments,
            'searchLimit' => self::SEARCH_LIMIT,
        ]);
    }
}
