<?php

namespace App\Http\Controllers;

use App\Models\Lesson;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/**
 * The page of the exercise form (App\Livewire\ExerciseForm), for whoever edits the course.
 */
class ExerciseController extends Controller
{
    public function edit(Lesson $lesson): View
    {
        Gate::authorize('update', $lesson->course);

        return view('exercises.edit', ['lesson' => $lesson]);
    }
}
