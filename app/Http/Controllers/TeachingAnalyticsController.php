<?php

namespace App\Http\Controllers;

use App\Models\Course;
use App\Support\CourseAnalytics;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\View\View;

/**
 * "Statistiques" (#38): where the students of one course stop watching, fail and drop out.
 * A teacher sees their own courses, an admin every course of the organisation, like "Mes cours".
 */
class TeachingAnalyticsController extends Controller
{
    public function __invoke(Request $request): View
    {
        Gate::authorize('teach');

        $courses = Course::query()
            ->unless(Gate::allows('administer'), fn ($q) => $q->where('owner_id', auth()->id()))
            ->withCount('students')
            ->orderBy('title')
            ->get(['id', 'title', 'owner_id', 'organization_id']);

        $course = null;

        if ($request->filled('course')) {
            $id = $request->query('course');
            abort_unless(is_string($id) && Str::isUuid($id), 404);

            // Scoped to the current organisation: another organisation's course is not found.
            $course = Course::query()->whereKey($id)->firstOrFail();
            Gate::authorize('update', $course);
        } elseif ($courses->isNotEmpty()) {
            // By default the course with the most students: the one with something to show.
            $course = Course::query()->findOrFail($courses->sortByDesc('students_count')->first()->id);
        }

        $analytics = $course ? new CourseAnalytics($course) : null;

        return view('teaching.analytics', [
            'courses' => $courses,
            'course' => $course,
            'summary' => $analytics?->summary(),
            'retention' => $analytics?->retention() ?? [],
            'exercises' => $analytics?->exercises() ?? [],
            'completion' => $analytics?->completion() ?? [],
        ]);
    }
}
