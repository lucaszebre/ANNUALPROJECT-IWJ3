<?php

namespace App\Http\Controllers;

use App\Enums\CourseLevel;
use App\Models\Category;
use App\Models\Course;
use App\Models\Scopes\OrganizationScope;
use App\Support\CourseProgress;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\View\View;

class CatalogController extends Controller
{
    /**
     * The courses come from Course::visibleTo, which already picks which organisations a user
     * may see: their related rows are read without the tenant scope too, or a visitor (who has
     * no organisation) would get courses with no category and no lessons.
     */
    private static function unscoped(): Closure
    {
        return fn (Builder|Relation $query) => $query->withoutGlobalScope(OrganizationScope::class);
    }

    /**
     * The catalogue: published courses, filtered by search, category or level.
     */
    public function index(Request $request): View
    {
        $user = $request->user();
        // Query strings can hold arrays (?q[]=x): anything that is not a string is ignored.
        $search = is_string($request->query('q')) ? trim($request->query('q')) : '';
        $category = is_string($request->query('categorie')) ? $request->query('categorie') : null;
        $level = is_string($request->query('niveau')) ? CourseLevel::tryFrom($request->query('niveau')) : null;

        $courses = Course::visibleTo($user)
            ->with(['owner', 'category' => self::unscoped()])
            ->withCount(['lessons' => self::unscoped()])
            ->when($search !== '', function ($query) use ($search) {
                $pattern = '%'.addcslashes($search, '%_\\').'%';
                $query->where(fn ($query) => $query
                    ->whereAny(['title', 'description'], 'ilike', $pattern)
                    ->orWhereHas('owner', fn ($owner) => $owner->where('name', 'ilike', $pattern)));
            })
            ->when($category, fn ($query) => $query->whereHas(
                'category',
                fn (Builder $categories) => self::unscoped()($categories)->where('slug', $category),
            ))
            ->when($level, fn ($query) => $query->where('level', $level))
            ->orderByDesc('published_at')
            ->orderBy('id') // stable order when courses share a publication time
            ->paginate(12)
            ->withQueryString();

        // Only the categories that have visible courses (categories belong to an organisation).
        $categories = Category::withoutGlobalScope(OrganizationScope::class)
            ->whereIn('id', Course::visibleTo($user)->select('category_id'))
            ->orderBy('name')
            ->get()
            // Several organisations can have the same category: one button per slug.
            ->unique('slug')
            ->values();

        return view('catalog.index', [
            'courses' => $courses,
            'categories' => $categories,
            'levels' => CourseLevel::cases(),
            'search' => $search,
            'activeCategory' => $category,
            'activeLevel' => $level,
        ]);
    }

    /**
     * A course page: presentation, programme and, for a student, their progress.
     */
    public function show(Request $request, string $course): View
    {
        $course = Course::visibleTo($request->user())
            ->with([
                'owner',
                'category' => self::unscoped(),
                'lessons' => self::unscoped(),
                'lessons.video' => self::unscoped(),
                'lessons.exercise' => self::unscoped(),
                'lessons.quiz' => self::unscoped(),
            ])
            ->findOrFail($course);

        return view('courses.show', [
            'course' => $course,
            'progress' => new CourseProgress($course, $request->user()),
        ]);
    }

    /**
     * "Commencer le cours": requires an account, so a visitor goes through the login page
     * and comes back here. Opens the current lesson once lesson pages exist (#23).
     */
    public function start(Request $request, string $course): RedirectResponse
    {
        $course = Course::visibleTo($request->user())->with(['lessons' => self::unscoped()])->findOrFail($course);
        $lesson = (new CourseProgress($course, $request->user()))->currentLesson();

        if ($lesson && Route::has('lessons.show') && Gate::allows('view', $lesson)) {
            return redirect()->route('lessons.show', $lesson);
        }

        return redirect()->to(route('courses.show', $course).'#programme');
    }
}
