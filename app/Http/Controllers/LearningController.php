<?php

namespace App\Http\Controllers;

use App\Enums\CourseStatus;
use App\Models\Course;
use App\Models\Lesson;
use App\Models\Organization;
use App\Models\User;
use App\Support\CourseProgress;
use App\Support\CurrentOrganization;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class LearningController extends Controller
{
    /**
     * "Mes apprentissages" (Figma "10 · Mes apprentissages"): the courses the student is
     * enrolled in (enrollments) in the current organisation, with their progress counted from
     * lesson_completions in the same query. The course worked on most recently is featured.
     */
    public function __invoke(Request $request): View
    {
        /** @var User $user */
        $user = $request->user();

        $courses = $user->enrolledCourses()
            ->where('status', CourseStatus::Published)
            ->with('owner')
            ->withCount([
                'lessons',
                'lessons as completed_lessons_count' => fn (Builder $lessons) => $lessons->whereExists(
                    DB::table('lesson_completions')
                        ->whereColumn('lesson_completions.lesson_id', 'lessons.id')
                        ->where('lesson_completions.user_id', $user->id),
                ),
            ])
            // When the student last completed a lesson of the course: the featured course.
            ->addSelect(['last_completed_at' => DB::table('lesson_completions')
                ->join('lessons', 'lessons.id', '=', 'lesson_completions.lesson_id')
                ->whereColumn('lessons.course_id', 'courses.id')
                ->where('lesson_completions.user_id', $user->id)
                ->selectRaw('max(lesson_completions.created_at)'),
            ])
            ->orderByRaw('last_completed_at desc nulls last')
            ->orderByDesc('enrollments.created_at')
            ->get()
            ->each(fn (Course $course) => $course->setAttribute(
                'progress_percent',
                CourseProgress::percentOf((int) $course->getAttribute('completed_lessons_count'), $course->lessons_count),
            ));

        [$finished, $inProgress] = $courses->partition(
            fn (Course $course) => $course->lessons_count > 0
                && (int) $course->getAttribute('completed_lessons_count') === $course->lessons_count,
        );

        $featured = $inProgress->first();

        return view('learning.index', [
            'courses' => $courses,
            'featured' => $featured,
            // The other courses: in progress first, then the finished ones.
            'others' => $inProgress->skip(1)->concat($finished)->values(),
            'inProgressCount' => $inProgress->count(),
            'finishedCount' => $finished->count(),
            ...$this->featuredDetails($featured, $user),
            'organization' => Organization::find(app(CurrentOrganization::class)->id()),
        ]);
    }

    /**
     * The lesson to resume in the featured course, its number, and the next exercises and quizzes
     * the student can take ("Ne perdez plus le fil").
     *
     * @return array{currentLesson: ?Lesson, currentLessonNumber: ?int, nextActivities: Collection<int, Lesson>}
     */
    private function featuredDetails(?Course $course, User $user): array
    {
        if ($course === null) {
            return ['currentLesson' => null, 'currentLessonNumber' => null, 'nextActivities' => collect()];
        }

        $course->load(['lessons.exercise', 'lessons.quiz']);
        $progress = new CourseProgress($course, $user);
        $current = $progress->currentLesson();
        $index = $current ? $course->lessons->search(fn (Lesson $lesson) => $lesson->is($current)) : false;

        return [
            'currentLesson' => $current,
            'currentLessonNumber' => $index === false ? null : $index + 1,
            'nextActivities' => $course->lessons
                ->filter(fn (Lesson $lesson) => ($lesson->exercise || $lesson->quiz)
                    && ! $progress->isCompleted($lesson)
                    && $progress->isUnlocked($lesson))
                ->take(2)
                ->values(),
        ];
    }
}
