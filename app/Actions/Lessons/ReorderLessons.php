<?php

namespace App\Actions\Lessons;

use App\Models\Course;
use App\Models\Lesson;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Gives the lessons of a course the order of $lessonIds, in one transaction.
 */
class ReorderLessons
{
    /**
     * @param  list<string>  $lessonIds  every lesson of the course, each once, in the new order
     */
    public function handle(Course $course, array $lessonIds): void
    {
        DB::transaction(function () use ($course, $lessonIds): void {
            Course::query()->whereKey($course->getKey())->lockForUpdate()->firstOrFail();

            // Checked under the lock, so a lesson added meanwhile cannot be left out.
            $current = $course->lessons()->pluck('id')->all();

            if (count($lessonIds) !== count($current) || array_diff($current, $lessonIds) !== []) {
                throw ValidationException::withMessages([
                    'lessons' => 'La liste doit contenir chaque leçon du cours une seule fois.',
                ]);
            }

            // Positions may repeat until the commit: the unique constraint is deferred.
            foreach ($lessonIds as $index => $id) {
                Lesson::query()->whereKey($id)->update(['position' => $index + 1]);
            }
        });
    }
}
