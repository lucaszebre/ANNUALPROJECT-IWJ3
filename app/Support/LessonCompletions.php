<?php

namespace App\Support;

use App\Enums\CompletionSource;
use App\Models\Lesson;
use Illuminate\Support\Facades\DB;

/**
 * Writes lesson_completions (data model 4.9). A lesson is completed by hand when it only has
 * a video or text; a lesson with an exercise or a quiz is completed when the student passes it.
 */
class LessonCompletions
{
    /**
     * Whether the student marks this lesson complete themselves (no exercise and no quiz).
     */
    public static function isManual(Lesson $lesson): bool
    {
        return ! $lesson->exercise()->exists() && ! $lesson->quiz()->exists();
    }

    /**
     * Records that a student completed a lesson. Only students enrolled in the course get a
     * completion (a teacher trying their own exercise does not), and completing it again keeps
     * the first completion and its source.
     */
    public static function record(string $userId, Lesson $lesson, CompletionSource $source): void
    {
        $enrolled = DB::table('enrollments')
            ->where('user_id', $userId)
            ->where('course_id', $lesson->course_id)
            ->exists();

        if (! $enrolled) {
            return;
        }

        DB::table('lesson_completions')->insertOrIgnore([
            'user_id' => $userId,
            'lesson_id' => $lesson->id,
            'source' => $source->value,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        CourseProgress::forgetShared();
    }

    /**
     * Removes a manual completion. A completion earned by passing an exercise or a quiz stays:
     * the student did pass it.
     */
    public static function undo(string $userId, Lesson $lesson): void
    {
        DB::table('lesson_completions')
            ->where('user_id', $userId)
            ->where('lesson_id', $lesson->id)
            ->where('source', CompletionSource::Manual->value)
            ->delete();

        CourseProgress::forgetShared();
    }
}
