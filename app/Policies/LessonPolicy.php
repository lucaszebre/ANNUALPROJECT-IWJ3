<?php

namespace App\Policies;

use App\Enums\CourseStatus;
use App\Models\Course;
use App\Models\Lesson;
use App\Models\User;
use App\Support\PrerequisiteGraph;
use Illuminate\Auth\Access\Response;

class LessonPolicy
{
    public function __construct(private PrerequisiteGraph $graph) {}

    /**
     * Whoever edits the course sees all its lessons; students see the lessons of the
     * published courses they are enrolled in, once their prerequisites are completed.
     */
    public function view(User $user, Lesson $lesson): Response
    {
        /** @var Course $course */
        $course = $lesson->course;

        if ($user->can('update', $course)) {
            return Response::allow();
        }

        if ($course->status !== CourseStatus::Published
            || ! $course->students()->whereKey($user->id)->exists()) {
            return Response::deny();
        }

        $missing = $this->graph->missingFor($user, $lesson);

        if ($missing->isNotEmpty()) {
            return Response::deny(__('Complete these lessons first: :lessons.', [
                'lessons' => $missing->pluck('title')->implode(', '),
            ]));
        }

        return Response::allow();
    }
}
