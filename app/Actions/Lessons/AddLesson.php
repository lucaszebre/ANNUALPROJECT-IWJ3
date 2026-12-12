<?php

namespace App\Actions\Lessons;

use App\Models\Course;
use App\Models\Lesson;
use Illuminate\Support\Facades\DB;

/**
 * Adds a lesson at the end of a course.
 */
class AddLesson
{
    /**
     * @param  array{title: string, content?: string|null}  $attributes
     */
    public function handle(Course $course, array $attributes): Lesson
    {
        return DB::transaction(function () use ($course, $attributes): Lesson {
            // Two lessons added at the same time must not get the same position.
            Course::query()->whereKey($course->getKey())->lockForUpdate()->firstOrFail();

            $position = (int) Lesson::query()->where('course_id', $course->getKey())->max('position') + 1;

            return $course->lessons()->create($attributes + ['position' => $position]);
        });
    }
}
