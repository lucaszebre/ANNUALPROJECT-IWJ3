<?php

namespace App\Http\Controllers;

use App\Enums\CourseStatus;
use App\Models\Course;
use App\Models\User;
use App\Support\CourseProgress;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class LearningController extends Controller
{
    /**
     * "Mes apprentissages": the courses the student is enrolled in (enrollments) in the current
     * organisation, with their progress counted from lesson_completions in the same query.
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

        return view('learning.index', [
            'inProgress' => $inProgress->values(),
            'finished' => $finished->values(),
        ]);
    }
}
