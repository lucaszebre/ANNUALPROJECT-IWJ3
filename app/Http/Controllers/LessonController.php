<?php

namespace App\Http\Controllers;

use App\Actions\Lessons\AddLesson;
use App\Actions\Lessons\DeleteLesson;
use App\Http\Requests\LessonRequest;
use App\Models\Course;
use App\Models\Lesson;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;

/**
 * Lesson editing by the teacher of the course.
 */
class LessonController extends Controller
{
    public function store(LessonRequest $request, Course $course, AddLesson $addLesson): RedirectResponse
    {
        $lesson = $addLesson->handle($course, $request->validated());

        return to_route('teaching.lessons.edit', $lesson)->with('toast', 'Leçon ajoutée.');
    }

    public function update(LessonRequest $request, Lesson $lesson): RedirectResponse
    {
        $lesson->update($request->validated());

        return back()->with('toast', 'Leçon modifiée.');
    }

    public function destroy(Lesson $lesson, DeleteLesson $deleteLesson): RedirectResponse
    {
        Gate::authorize('delete', $lesson);
        $course = $lesson->course;

        $deleteLesson->handle($lesson);

        return to_route('teaching.courses.edit', $course)->with('toast', 'Leçon supprimée.');
    }
}
