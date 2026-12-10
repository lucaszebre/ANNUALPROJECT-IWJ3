<?php

namespace App\Http\Controllers;

use App\Actions\Lessons\ReorderLessons;
use App\Http\Requests\ReorderLessonsRequest;
use App\Models\Course;
use Illuminate\Http\RedirectResponse;

class LessonOrderController extends Controller
{
    public function update(ReorderLessonsRequest $request, Course $course, ReorderLessons $reorder): RedirectResponse
    {
        $reorder->handle($course, $request->validated('lessons'));

        return back()->with('status', 'Ordre des leçons enregistré.');
    }
}
