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
 * Lesson editing by the teacher of the course. The editor page comes with #19.
 */
class LessonController extends Controller
{
    public function store(LessonRequest $request, Course $course, AddLesson $addLesson): RedirectResponse
    {
        $addLesson->handle($course, $request->validated());

        return back()->with('status', 'Leçon ajoutée.');
    }

    public function update(LessonRequest $request, Lesson $lesson): RedirectResponse
    {
        $lesson->update($request->validated());

        return back()->with('status', 'Leçon modifiée.');
    }

    public function destroy(Lesson $lesson, DeleteLesson $deleteLesson): RedirectResponse
    {
        Gate::authorize('update', $lesson->course);

        $deleteLesson->handle($lesson);

        return back()->with('status', 'Leçon supprimée.');
    }
}
