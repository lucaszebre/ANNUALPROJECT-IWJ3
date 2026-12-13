<?php

namespace App\Actions\Exercises;

use App\Models\Exercise;
use App\Models\ExerciseTest;
use App\Models\Lesson;
use Illuminate\Support\Facades\DB;

/**
 * Creates or updates the exercise of a lesson and its tests, from validated data (#29).
 *
 * Tests are updated in place by id, so editing a test keeps the students' results for it;
 * only a removed test loses them (cascade). Ids sent by the browser are only looked up among
 * this exercise's own tests: an unknown id makes a new test, never edits another exercise's.
 */
class SaveExercise
{
    /**
     * @param  array{language: string, statement: string, starter_code: ?string, solution_code: string, time_limit_ms: int, memory_limit_mb: int}  $attributes
     * @param  list<array{id: ?string, name: string, stdin: ?string, expected_stdout: string, is_hidden: bool}>  $tests
     */
    public function handle(Lesson $lesson, array $attributes, array $tests): Exercise
    {
        return DB::transaction(function () use ($lesson, $attributes, $tests): Exercise {
            // Two first saves at once would both insert: lock the lesson, then look.
            Lesson::query()->whereKey($lesson->id)->lockForUpdate()->firstOrFail();

            $exercise = Exercise::query()->where('lesson_id', $lesson->id)->lockForUpdate()->first()
                ?? new Exercise(['lesson_id' => $lesson->id, 'organization_id' => $lesson->organization_id]);

            $exercise->fill($attributes);
            $changed = ! $exercise->exists || $exercise->isDirty();
            $exercise->save();

            $existing = $exercise->tests()->get()->keyBy('id');
            $kept = [];

            foreach ($tests as $index => $data) {
                /** @var ExerciseTest $test */
                $test = ($data['id'] !== null ? $existing->get($data['id']) : null) ?? $exercise->tests()->make();

                $test->fill([
                    'position' => $index + 1,
                    'name' => $data['name'],
                    'stdin' => $data['stdin'] === '' ? null : $data['stdin'],
                    'expected_stdout' => $data['expected_stdout'],
                    'is_hidden' => $data['is_hidden'],
                ]);
                $changed = $changed || ! $test->exists || $test->isDirty();
                $test->save();

                $kept[] = $test->id;
            }

            // (exercise_id, position) is unique but deferred: positions may swap in between.
            $removed = $exercise->tests()->whereNotIn('id', $kept)->delete();

            // A reference run older than this no longer proves the exercise can be solved.
            if ($changed || $removed > 0) {
                $exercise->forceFill(['content_changed_at' => now()])->save();
            }

            return $exercise->refresh();
        });
    }
}
