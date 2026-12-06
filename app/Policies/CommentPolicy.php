<?php

namespace App\Policies;

use App\Enums\CommentStatus;
use App\Models\Comment;
use App\Models\Course;
use App\Models\Lesson;
use App\Models\User;

class CommentPolicy
{
    public function view(User $user, Comment $comment): bool
    {
        if (CommentStatus::tryFrom((string) $comment->getRawOriginal('status')) !== CommentStatus::Visible) {
            return false;
        }

        $lesson = $comment->lesson()->first();

        return $lesson instanceof Lesson
            && app(LessonPolicy::class)->view($user, $lesson);
    }

    public function create(User $user, Lesson $lesson): bool
    {
        return app(LessonPolicy::class)->view($user, $lesson);
    }

    public function update(User $user, Comment $comment): bool
    {
        return CommentStatus::tryFrom((string) $comment->getRawOriginal('status')) === CommentStatus::Visible
            && $comment->user_id === $user->getKey()
            && $this->view($user, $comment);
    }

    public function delete(User $user, Comment $comment): bool
    {
        return $this->update($user, $comment);
    }

    public function moderate(User $user, Comment $comment): bool
    {
        if (CommentStatus::tryFrom((string) $comment->getRawOriginal('status')) !== CommentStatus::Visible) {
            return false;
        }

        $lesson = $comment->lesson()->first();

        if (! $lesson instanceof Lesson) {
            return false;
        }

        $course = $lesson->course()->first();

        return $course instanceof Course
            && app(CoursePolicy::class)->canManageCourse($user, $course);
    }
}
