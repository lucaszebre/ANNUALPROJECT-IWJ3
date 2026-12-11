<?php

namespace App\Actions\Lessons;

use App\Enums\CourseStatus;
use App\Models\Course;
use App\Models\Lesson;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Deletes a lesson and closes the gap in the positions. A published course keeps at least
 * one lesson: the other side of the publish rule (#15).
 */
class DeleteLesson
{
    public function handle(Lesson $lesson): void
    {
        DB::transaction(function () use ($lesson): void {
            $course = Course::query()->whereKey($lesson->course_id)->lockForUpdate()->firstOrFail();

            // Read again under the course lock: a reorder may have moved the lesson since route binding.
            $fresh = Lesson::query()
                ->whereKey($lesson->getKey())
                ->where('course_id', $course->getKey())
                ->lockForUpdate()
                ->first();

            if ($fresh === null) {
                return; // already deleted by a concurrent request
            }

            if ($course->status === CourseStatus::Published && $course->lessons()->count() <= 1) {
                throw ValidationException::withMessages([
                    'lesson' => 'Un cours publié garde au moins une leçon. Repassez-le en brouillon pour supprimer sa dernière leçon.',
                ]);
            }

            $position = $fresh->position;
            $fresh->delete();

            // One UPDATE; the unique (course_id, position) constraint is only checked at commit.
            Lesson::query()
                ->where('course_id', $course->getKey())
                ->where('position', '>', $position)
                ->decrement('position');
        });
    }
}
