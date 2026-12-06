<?php

namespace App\Actions\Courses;

use App\Enums\CourseStatus;
use App\Models\Course;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Publishes a course. A course without any lesson cannot be published (PDF › Règles importantes).
 */
class PublishCourse
{
    public function handle(Course $course): Course
    {
        return DB::transaction(function () use ($course): Course {
            // Lock the course row so a lesson cannot be deleted between the check and the update.
            $locked = Course::query()->whereKey($course->getKey())->lockForUpdate()->firstOrFail();

            if (! $locked->lessons()->exists()) {
                throw ValidationException::withMessages([
                    'course' => 'Ajoutez au moins une leçon avant de publier ce cours.',
                ]);
            }

            if ($locked->status !== CourseStatus::Published) {
                $locked->forceFill([
                    'status' => CourseStatus::Published,
                    'published_at' => now(),
                ])->save();
            }

            return $course->refresh();
        });
    }
}
