<?php

namespace App\Livewire\Lessons;

use App\Enums\TranscriptStatus;
use App\Models\Lesson;
use App\Models\TranscriptSegment;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Component;

class TranscriptSearch extends Component
{
    #[Locked]
    public string $lessonId;

    public string $search = '';

    public function mount(Lesson $lesson): void
    {
        Gate::authorize('view', $lesson);

        $this->lessonId = $lesson->id;
    }

    public function render(): View
    {
        auth()->user()?->loadMissing('memberships');

        $lesson = Lesson::query()
            ->with(['course', 'video'])
            ->findOrFail($this->lessonId);

        Gate::authorize('view', $lesson);

        $segments = collect();

        if (
            filled(trim($this->search))
            && $lesson->video
            && $lesson->video->transcript_status === TranscriptStatus::Ready
        ) {
            $segments = TranscriptSegment::query()
                ->where('video_id', $lesson->video->id)
                ->search(trim($this->search))
                ->orderBy('start_ms')
                ->limit(20)
                ->get();
        }

        return view('livewire.lessons.transcript-search', [
            'lesson' => $lesson,
            'segments' => $segments,
        ]);
    }
}
