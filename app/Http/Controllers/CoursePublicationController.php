<?php

namespace App\Http\Controllers;

use App\Actions\Courses\PublishCourse;
use App\Enums\CourseStatus;
use App\Models\Course;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;

class CoursePublicationController extends Controller
{
    public function store(Course $course, PublishCourse $publish): RedirectResponse
    {
        Gate::authorize('update', $course);

        $publish->handle($course);

        return back()->with('status', 'Cours publié.');
    }

    public function destroy(Course $course): RedirectResponse
    {
        Gate::authorize('update', $course);

        $course->forceFill(['status' => CourseStatus::Draft, 'published_at' => null])->save();

        return back()->with('status', 'Cours repassé en brouillon.');
    }
}
