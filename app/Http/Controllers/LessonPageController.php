<?php

namespace App\Http\Controllers;

use App\Enums\CommentStatus;
use App\Enums\CompletionSource;
use App\Enums\MemberRole;
use App\Models\Comment;
use App\Models\Course;
use App\Models\Lesson;
use App\Models\User;
use App\Support\CourseProgress;
use App\Support\Markdown;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

class LessonPageController extends Controller
{
    public function show(Request $request, Lesson $lesson): View|RedirectResponse
    {
        $this->authorizeCurrentOrganization($lesson);
        $course = $lesson->course;
        abort_if($course === null, 404);

        Gate::authorize('view', $lesson);

        $lesson->load(['course.lessons.video', 'video']);
        $course = $lesson->course;
        $lessons = $course->lessons;
        $markers = Comment::query()
            ->where('lesson_id', $lesson->id)
            ->whereNull('parent_id')
            ->where('status', CommentStatus::Visible)
            ->whereNotNull('timecode_seconds')
            ->orderBy('timecode_seconds')
            ->get(['id', 'timecode_seconds'])
            ->groupBy('timecode_seconds');
        /** @var User $user */
        $user = $request->user();
        $progress = new CourseProgress($course, $user);
        $isEnrolledStudent = $this->isEnrolledStudent($user, $course);

        if ($isEnrolledStudent && ! $progress->isUnlocked($lesson)) {
            return redirect()->to(route('courses.show', $course).'#programme');
        }

        $completedIds = $lessons
            ->filter(fn (Lesson $item) => $progress->isCompleted($item))
            ->modelKeys();
        $lockedLessonIds = $isEnrolledStudent
            ? $lessons->filter(fn (Lesson $item) => ! $progress->isUnlocked($item))->modelKeys()
            : [];

        $index = $lessons->search(fn (Lesson $item) => $item->is($lesson));

        return view('lessons.show', [
            'lesson' => $lesson,
            'markers' => $markers,
            'course' => $course,
            'lessons' => $lessons,
            'lessonNumber' => $index === false ? null : $index + 1,
            'completedIds' => $completedIds,
            'lockedLessonIds' => $lockedLessonIds,
            'isEnrolledStudent' => $isEnrolledStudent,
            'previousLesson' => $index > 0 ? $lessons[$index - 1] : null,
            'nextLesson' => $index !== false && $index < $lessons->count() - 1 ? $lessons[$index + 1] : null,
            'markdown' => Markdown::toSafeHtml($lesson->content),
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
        $course = $lesson->course;
        abort_if($course === null, 404);

        Gate::authorize('view', $lesson);

        /** @var User $user */
        $user = $request->user();
        abort_unless($this->isEnrolledStudent($user, $course), 403);

        abort_unless((new CourseProgress($course, $user))->isUnlocked($lesson), 403);

        DB::table('lesson_completions')->insertOrIgnore([
            'user_id' => $user->id,
            'lesson_id' => $lesson->id,
            'source' => CompletionSource::Manual->value,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return redirect()->route('lessons.show', $lesson);
    }

    private function isEnrolledStudent(User $user, Course $course): bool
    {
        return $user->roleIn($course->organization_id) === MemberRole::Student
            && $course->students()->whereKey($user->getKey())->exists();
    }
}
