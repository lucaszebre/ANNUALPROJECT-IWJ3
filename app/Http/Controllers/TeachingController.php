
<?php

namespace App\Http\Controllers;

use App\Enums\CourseLevel;
use App\Enums\CoverTone;
use App\Models\Category;
use App\Models\Course;
use App\Models\Lesson;
use App\Support\PrerequisiteGraph;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/**
 * Teacher pages (#19): my courses, course form, lesson editor.
 * The writes go through CourseController, LessonController,
 * LessonOrderController and LessonVideoUploadController.
 */
class TeachingController extends Controller
{
    public function index(): View
    {
        Gate::authorize('teach');

        // A teacher sees their own courses;
        // an admin manages every course of the organization.
        $courses = Course::query()
            ->unless(
                Gate::allows('administer'),
                fn ($q) => $q->where('owner_id', auth()->id())
            )
            ->with('category')
            ->withCount('lessons')
            ->latest('updated_at')
            ->get();

        return view('teaching.index', [
            'courses' => $courses,
        ]);
    }

    public function createCourse(): View
    {
        Gate::authorize('create', Course::class);

        return view('teaching.course', [
            'course' => new Course([
                'level' => CourseLevel::Beginner,
                'cover_tone' => CoverTone::Soft,
            ]),
            'categories' => $this->categories(),
        ]);
    }

    public function editCourse(Course $course): View
    {
        Gate::authorize('update', $course);

        // contentSummary() needs video, exercise and quiz loaded.
        $course->load([
            'lessons.video',
            'lessons.exercise',
            'lessons.quiz',
        ]);

        return view('teaching.course', [
            'course' => $course,
            'categories' => $this->categories(),
        ]);
    }

    public function editLesson(
        Lesson $lesson,
        PrerequisiteGraph $graph
    ): View {
        Gate::authorize('update', $lesson);

        // Preserve all existing lesson editor features
        // and load the quiz relations.
        $lesson->load([
            'course',
            'video',
            'prerequisites',
            'exercise' => fn ($query) => $query->withCount('tests'),
            'quiz.questions.choices',
        ]);

        return view('teaching.lesson', [
            'lesson' => $lesson,
            'otherLessons' => $lesson->course
                ->lessons()
                ->whereKeyNot($lesson->id)
                ->get(['id', 'title', 'position']),
            'prerequisiteIds' => $lesson->prerequisites
                ->pluck('id')
                ->all(),
            'dependentIds' => $graph->dependentsOf($lesson),
        ]);
    }

    /** @return array<string, string> */
    private function categories(): array
    {
        return ['' => 'Sans catégorie']
            + Category::orderBy('name')
                ->pluck('name', 'id')
                ->all();
    }
}
