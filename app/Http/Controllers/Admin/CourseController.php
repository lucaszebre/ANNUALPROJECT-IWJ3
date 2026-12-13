<?php

namespace App\Http\Controllers\Admin;

use App\Enums\CourseStatus;
use App\Http\Controllers\Controller;
use App\Models\Course;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Admin panel (#41): every course of the organisation, whoever teaches it (frames 42 and 42b).
 * Unpublishing reuses the teachers' route (courses.unpublish); deleting asks for the title.
 */
class CourseController extends Controller
{
    public function index(Request $request): View
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::enum(CourseStatus::class)],
        ]);

        $search = trim($filters['q'] ?? '');

        $courses = Course::query()
            ->with(['owner', 'category'])
            ->withCount(['lessons', 'students'])
            ->when($search !== '', function (Builder $query) use ($search): void {
                $query->whereRaw('lower(title) like ?', ['%'.addcslashes(mb_strtolower($search), '%_\\').'%']);
            })
            ->when($filters['status'] ?? null, fn (Builder $query, string $status) => $query->where('status', $status))
            ->latest('updated_at')
            ->paginate(20)
            ->withQueryString();

        return view('admin.courses', [
            'courses' => $courses,
            'filters' => $filters,
        ]);
    }

    public function destroy(Request $request, Course $course): RedirectResponse
    {
        Gate::authorize('delete', $course);

        // Frame 42b: the admin types the title, so a course of a colleague is not deleted by a stray click.
        $request->validateWithBag("delete-{$course->id}", [
            'confirmation' => ['required', 'string', Rule::in([$course->title])],
        ], [
            'confirmation.in' => 'Saisissez exactement le titre du cours.',
        ]);

        $course->delete(); // soft delete, like CourseController::destroy

        return to_route('admin.courses')->with('toast', "Cours « {$course->title} » supprimé.");
    }
}
