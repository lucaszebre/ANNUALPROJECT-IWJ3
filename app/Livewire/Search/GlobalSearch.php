<?php

namespace App\Livewire\Search;

use App\Enums\CourseStatus;
use App\Enums\MemberRole;
use App\Models\Course;
use App\Models\TranscriptSegment;
use App\Models\User;
use App\Support\CurrentOrganization;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Livewire\Component;

class GlobalSearch extends Component
{
    private const MAX_SEARCH_LENGTH = 120;

    public string $search = '';

    public function mount(): void
    {
        $query = request()->query('q', '');
        $this->search = is_string($query) ? mb_substr($query, 0, self::MAX_SEARCH_LENGTH) : '';
    }

    public function render(): View
    {
        $user = auth()->user();
        abort_unless($user instanceof User, 403);

        $term = trim(mb_substr($this->search, 0, self::MAX_SEARCH_LENGTH));
        $courses = collect();
        $segments = collect();

        if ($term !== '') {
            $courseQuery = Course::query()->whereRaw(
                "search_vector @@ (websearch_to_tsquery('french_unaccent', ?) || websearch_to_tsquery('english_unaccent', ?))",
                [$term, $term],
            );
            $this->applyVisibility($courseQuery, $user);

            $courses = $courseQuery
                ->orderBy('title')
                ->limit(10)
                ->get();

            $segments = TranscriptSegment::query()
                ->select('transcript_segments.*')
                ->selectRaw(
                    "ts_headline(search_config, text, websearch_to_tsquery(search_config, ?), 'StartSel=__MATCH_START__,StopSel=__MATCH_END__,MaxWords=35,MinWords=15') as highlighted_text",
                    [$term],
                )
                ->with(['video.lesson.course'])
                ->search($term)
                ->whereHas('video.lesson.course', fn (Builder $query) => $this->applyVisibility($query, $user))
                ->orderByRaw(
                    'ts_rank(search_vector, websearch_to_tsquery(search_config, ?)) DESC',
                    [$term],
                )
                ->orderBy('video_id')
                ->orderBy('start_ms')
                ->limit(30)
                ->get()
                ->filter(fn (TranscriptSegment $segment) => $segment->video?->lesson
                    && Gate::allows('view', $segment->video->lesson))
                ->values();
        }

        return view('livewire.search.global-search', [
            'courses' => $courses,
            'segments' => $segments,
            'term' => $term,
        ]);
    }

    /**
     * Keep global search inside the selected organisation and the same course access rules
     * used by CoursePolicy.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     */
    private function applyVisibility(Builder $query, User $user): void
    {
        $organizationId = app(CurrentOrganization::class)->id();
        $role = $organizationId === null ? null : $user->roleIn($organizationId);

        if ($role === MemberRole::Admin) {
            return;
        }

        if ($role === MemberRole::Teacher) {
            $query->where('owner_id', $user->getKey());

            return;
        }

        if ($role === MemberRole::Student) {
            $query->where('status', CourseStatus::Published)
                ->whereHas('students', fn (Builder $students) => $students->whereKey($user->getKey()));

            return;
        }

        $query->whereRaw('1 = 0');
    }
}
