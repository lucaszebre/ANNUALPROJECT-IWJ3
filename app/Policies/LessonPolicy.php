<?php

namespace App\Policies;

use App\Models\Course;
use App\Models\Lesson;
use App\Models\User;
use App\Support\CourseProgress;
use Illuminate\Auth\Access\Response;

class LessonPolicy
{
    /**
     * Whoever can see the course sees its lessons; students only once their prerequisites are
     * completed. Whoever manages the course sees every lesson, locked or not.
     */
    public function view(User $user, Lesson $lesson): Response
    {
        $course = $lesson->course;
        $courses = app(CoursePolicy::class);

        if (! $course instanceof Course || ! $courses->view($user, $course)) {
            return Response::deny();
        }

        if ($courses->canManageCourse($user, $course)) {
            return Response::allow();
        }

        // The rule of the course and lesson pages (CourseProgress), so they never disagree.
        $missing = CourseProgress::shared($course, $user)->missingPrerequisites($lesson);

        if ($missing->isNotEmpty()) {
            return Response::deny(__('Complete these lessons first: :lessons.', [
                'lessons' => $missing->pluck('title')->implode(', '),
            ]));
        }

        return Response::allow();
    }

    public function create(User $user, Course $course): bool
    {
        return app(CoursePolicy::class)->canManageCourse($user, $course);
    }

    public function update(User $user, Lesson $lesson): bool
    {
        $course = $lesson->course()->first();

        return $course instanceof Course
            && app(CoursePolicy::class)->canManageCourse($user, $course);
    }

    public function delete(User $user, Lesson $lesson): bool
    {
        $course = $lesson->course()->first();

        return $course instanceof Course
            && app(CoursePolicy::class)->canManageCourse($user, $course);
    }
}
