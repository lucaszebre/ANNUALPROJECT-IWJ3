<?php

namespace App\Http\Controllers;

use App\Models\Lesson;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\View\View;

class LessonPageController extends Controller
{
    public function show(Lesson $lesson): View
    {
        $this->authorizeCurrentOrganization($lesson);
        Gate::authorize('view', $lesson);

        $lesson->load(['course.lessons.video', 'video']);
        $course = $lesson->course;
        $lessons = $course->lessons;
        $completedIds = auth()->user()->completedLessons()
            ->whereIn('lessons.id', $lessons->modelKeys())
            ->pluck('lessons.id')
            ->all();

        $index = $lessons->search(fn (Lesson $item) => $item->is($lesson));

        return view('lessons.show', [
            'lesson' => $lesson,
            'course' => $course,
            'lessons' => $lessons,
            'lessonNumber' => $index === false ? null : $index + 1,
            'completedIds' => $completedIds,
            'previousLesson' => $index > 0 ? $lessons[$index - 1] : null,
            'nextLesson' => $index !== false && $index < $lessons->count() - 1 ? $lessons[$index + 1] : null,
            'markdown' => $lesson->content === null ? null : Str::markdown($lesson->content, [
                'html_input' => 'strip',
                'allow_unsafe_links' => false,
            ]),
        ]);
    }

    private function authorizeCurrentOrganization(Lesson $lesson): void
    {
        abort_unless(
            $lesson->organization_id === request()->session()->get('current_organization_id'),
            404,
        );
    }

    public function complete(Request $request, Lesson $lesson): RedirectResponse
    {
        $this->authorizeCurrentOrganization($lesson);
        Gate::authorize('view', $lesson);

        /** @var User $user */
        $user = $request->user();

        DB::table('lesson_completions')->insertOrIgnore([
            'user_id' => $user->id,
            'lesson_id' => $lesson->id,
            'source' => 'manual',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return redirect()->route('lessons.show', $lesson)->with('status', 'lesson-completed');
    }
}
