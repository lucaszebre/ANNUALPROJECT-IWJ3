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
use App\Support\LessonCompletions;
use App\Support\Markdown;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

class LessonPageController extends Controller
{
    public function show(Request $request, Lesson $lesson): View|RedirectResponse
    {
        $this->authorizeCurrentOrganization($lesson);

        $course = $lesson->course;
        abort_if($course === null, 404);

        /** @var User $user */
        $user = $request->user();

        $progress = CourseProgress::shared($course, $user);
        $isEnrolledStudent = $this->isEnrolledStudent($user, $course);

        // Preserve the prerequisite/locked-lesson redirect from develop.
        if ($isEnrolledStudent && ! $progress->isUnlocked($lesson)) {
            return redirect()->to(
                route('courses.show', $course).'#programme'
            );
        }

        Gate::authorize('view', $lesson);

        // Load all relations required by the lesson page and quiz.
        $lesson->load([
            'course.lessons.video',
            'video',
            'exercise',
            'quiz.questions.choices',
        ]);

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

        // Only the owner teacher can test the quiz without being enrolled.
        $isCourseOwner =
            $user->roleIn($course->organization_id) === MemberRole::Teacher
            && $course->owner_id === $user->getKey();

        $canTakeQuiz = $isEnrolledStudent || $isCourseOwner;
        $canTrackProgress = $isEnrolledStudent || $isCourseOwner;

        $quizAttempt = null;

        if ($canTakeQuiz && $lesson->quiz !== null) {
            // Prefer a successful attempt if one exists.
            $quizAttempt = $lesson->quiz->attempts()
                ->where('user_id', $user->getKey())
                ->where('passed', true)
                ->latest()
                ->first();

            // Otherwise, display the user's most recent attempt.
            if ($quizAttempt === null) {
                $quizAttempt = $lesson->quiz->attempts()
                    ->where('user_id', $user->getKey())
                    ->latest()
                    ->first();
            }
        }

        $completedIds = $lessons
            ->filter(fn (Lesson $item) => $progress->isCompleted($item))
            ->modelKeys();

        // Enrolled students see locked lessons; teachers see all lessons.
        $lockedLessonIds = $isEnrolledStudent
            ? $lessons
                ->filter(fn (Lesson $item) => ! $progress->isUnlocked($item))
                ->modelKeys()
            : [];

        $index = $lessons->search(
            fn (Lesson $item) => $item->is($lesson)
        );

        return view('lessons.show', [
            'lesson' => $lesson,
            'markers' => $markers,
            'course' => $course,
            'lessons' => $lessons,
            'lessonNumber' => $index === false ? null : $index + 1,
            'completedIds' => $completedIds,
            'lockedLessonIds' => $lockedLessonIds,
            'isEnrolledStudent' => $isEnrolledStudent,
            'canTakeQuiz' => $canTakeQuiz,
            'canTrackProgress' => $canTrackProgress,
            'quizAttempt' => $quizAttempt,
            'isManualCompletion' => $lesson->exercise === null && $lesson->quiz === null,
            'completionSource' => $canTrackProgress
                ? $user->completedLessons()
                    ->whereKey($lesson->id)
                    ->value('lesson_completions.source')
                : null,
            'previousLesson' => $index > 0
                ? $lessons[$index - 1]
                : null,
            'nextLesson' => $index !== false
                && $index < $lessons->count() - 1
                    ? $lessons[$index + 1]
                    : null,
            'markdown' => Markdown::toSafeHtml($lesson->content),
        ]);
    }

    private function authorizeCurrentOrganization(Lesson $lesson): void
    {
        abort_unless(
            $lesson->organization_id === request()
                ->session()
                ->get('current_organization_id'),
            404,
        );
    }

    /**
     * "Marquer comme terminée":
     * only for a lesson without exercise or quiz.
     */
    public function complete(
        Request $request,
        Lesson $lesson
    ): RedirectResponse {
        $user = $this->authorizeStudentCompletion($request, $lesson);

        abort_unless(
            (new CourseProgress($lesson->course, $user))
                ->isUnlocked($lesson),
            403
        );

        LessonCompletions::record(
            $user->id,
            $lesson,
            CompletionSource::Manual
        );

        return redirect()->route('lessons.show', $lesson);
    }

    /**
     * Undo a manual completion.
     */
    public function uncomplete(
        Request $request,
        Lesson $lesson
    ): RedirectResponse {
        $user = $this->authorizeStudentCompletion($request, $lesson);

        LessonCompletions::undo($user->id, $lesson);

        return redirect()->route('lessons.show', $lesson);
    }

    /**
     * Only an enrolled student can manually complete a lesson,
     * and only if it has no exercise or quiz.
     */
    private function authorizeStudentCompletion(
        Request $request,
        Lesson $lesson
    ): User {
        $this->authorizeCurrentOrganization($lesson);

        $course = $lesson->course;
        abort_if($course === null, 404);

        Gate::authorize('view', $lesson);

        /** @var User $user */
        $user = $request->user();

        abort_unless(
            $this->isEnrolledStudent($user, $course),
            403
        );

        abort_unless(
            LessonCompletions::isManual($lesson),
            403
        );

        return $user;
    }

    private function isEnrolledStudent(
        User $user,
        Course $course
    ): bool {
        return $user->roleIn($course->organization_id)
                === MemberRole::Student
            && $course->students()
                ->whereKey($user->getKey())
                ->exists();
    }
}
