<?php

namespace App\Policies;

use App\Enums\CommentStatus;
use App\Enums\MemberRole;
use App\Models\Comment;
use App\Models\Course;
use App\Models\Lesson;
use App\Models\User;
use App\Support\CurrentOrganization;

class CommentPolicy
{
    public function viewUnansweredInbox(User $user): bool
    {
        $organizationId = app(CurrentOrganization::class)->id();

        return $organizationId !== null
            && $user->roleIn($organizationId) === MemberRole::Teacher
            && $user->ownedCourses()->exists();
    }

    public function view(User $user, Comment $comment): bool
    {
        if ($comment->status !== CommentStatus::Visible) {
            return false;
        }

        $lesson = $comment->lesson;

        return $lesson instanceof Lesson
            && app(LessonPolicy::class)->view($user, $lesson)->allowed();
    }

    public function create(User $user, Lesson $lesson): bool
    {
        return app(LessonPolicy::class)->view($user, $lesson)->allowed();
    }

    public function update(User $user, Comment $comment): bool
    {
        return ! $comment->trashed()
            && $comment->status === CommentStatus::Visible
            && $comment->user_id === $user->getKey()
            && $this->view($user, $comment);
    }

    public function reply(User $user, Comment $comment): bool
    {
        if ($comment->trashed() || $comment->parent_id !== null || $comment->status !== CommentStatus::Visible) {
            return false;
        }

        $lesson = $comment->lesson;

        if (! $lesson instanceof Lesson) {
            return false;
        }

        $course = $lesson->course;

        return $course instanceof Course
            && $user->roleIn($lesson->organization_id) === MemberRole::Teacher
            && $course->owner_id === $user->getKey()
            && app(LessonPolicy::class)->view($user, $lesson)->allowed();
    }

    public function delete(User $user, Comment $comment): bool
    {
        if ($comment->deleted_at !== null || $comment->user_id !== $user->getKey()) {
            return false;
        }

        $lesson = $comment->lesson;

        return $lesson instanceof Lesson
            && app(LessonPolicy::class)->view($user, $lesson)->allowed();
    }

    public function report(User $user, Comment $comment): bool
    {
        return ! $comment->trashed()
            && $comment->status === CommentStatus::Visible
            && $comment->user_id !== $user->getKey()
            && $this->view($user, $comment);
    }

    public function moderate(User $user, Comment $comment): bool
    {
        if ($comment->deleted_at !== null) {
            return false;
        }

        $lesson = $comment->lesson;

        return $lesson instanceof Lesson && $this->moderateLesson($user, $lesson);
    }

    public function moderateLesson(User $user, Lesson $lesson): bool
    {
        $course = $lesson->course;

        return $course instanceof Course && app(CoursePolicy::class)->canManageCourse($user, $course);
    }
}
