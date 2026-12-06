<?php

namespace App\Http\Controllers;

use App\Enums\CourseStatus;
use App\Http\Requests\CourseRequest;
use App\Models\Course;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

/**
 * Course creation and editing by teachers. The pages (my courses, course form) come with #19.
 */
class CourseController extends Controller
{
    public function store(CourseRequest $request): RedirectResponse
    {
        Course::create($request->validated() + [
            'owner_id' => $request->user()->id,
            'slug' => $this->uniqueSlug($request->validated('title')),
            'status' => CourseStatus::Draft,
        ]);

        return back()->with('status', 'Cours créé en brouillon.');
    }

    public function update(CourseRequest $request, Course $course): RedirectResponse
    {
        // The slug is kept: pages link to courses by id, and a stable slug avoids surprises.
        $course->update($request->validated());

        return back()->with('status', 'Cours modifié.');
    }

    public function destroy(Course $course): RedirectResponse
    {
        // TODO once #83 is merged: Gate::authorize('delete', $course);
        Gate::authorize('update', $course);

        $course->delete(); // soft delete

        return back()->with('status', 'Cours supprimé.');
    }

    /**
     * Slug unique in the organization (unique index organization_id + slug), deleted courses included.
     */
    private function uniqueSlug(string $title): string
    {
        $base = Str::slug($title) ?: 'cours';
        $slug = $base;

        for ($i = 2; Course::withTrashed()->where('slug', $slug)->exists(); $i++) {
            $slug = "{$base}-{$i}";
        }

        return $slug;
    }
}
