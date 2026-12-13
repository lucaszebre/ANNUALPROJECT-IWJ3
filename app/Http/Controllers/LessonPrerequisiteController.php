<?php

namespace App\Http\Controllers;

use App\Http\Requests\UpdateLessonPrerequisitesRequest;
use App\Models\Lesson;
use App\Support\PrerequisiteGraph;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;

/**
 * The teacher picks the lessons to complete before this one (the "Prérequis" card of the lesson editor).
 */
class LessonPrerequisiteController extends Controller
{
    public function update(UpdateLessonPrerequisitesRequest $request, Lesson $lesson, PrerequisiteGraph $graph): JsonResponse|RedirectResponse
    {
        /** @var list<string> $ids */
        $ids = $request->validated('prerequisite_ids');

        $graph->sync($lesson, $ids);

        if ($request->expectsJson()) {
            return response()->json([
                'prerequisite_ids' => $lesson->prerequisites()->orderBy('position')->pluck('lessons.id'),
            ]);
        }

        return back()->with('toast', __('Prerequisites saved.'));
    }
}
