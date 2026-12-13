<?php

namespace App\Actions\Quizzes;

use App\Models\Lesson;
use App\Models\Quiz;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SaveQuiz
{
    /**
     * Creates a quiz and all its questions and choices.
     *
     * @param array{
     *     pass_threshold_percent: int,
     *     questions: array<int, array{
     *         prompt: string,
     *         multiple: bool,
     *         choices: array<int, array{
     *             label: string,
     *             is_correct: bool
     *         }>
     *     }>
     * } $attributes
     */
    public function handle(Lesson $lesson, array $attributes): Quiz
    {
        return DB::transaction(function () use ($lesson, $attributes): Quiz {
            $lockedLesson = Lesson::query()
                ->whereKey($lesson->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedLesson->quiz()->exists()) {
                throw ValidationException::withMessages([
                    'quiz' => 'Un quiz existe déjà pour cette leçon.',
                ]);
            }

            $quiz = $lockedLesson->quiz()->create([
                'pass_threshold_percent' => $attributes['pass_threshold_percent'],
            ]);

            foreach (array_values($attributes['questions']) as $questionIndex => $questionData) {
                $question = $quiz->questions()->create([
                    'position' => $questionIndex + 1,
                    'prompt' => $questionData['prompt'],
                    'multiple' => $questionData['multiple'],
                ]);

                foreach ($questionData['choices'] as $choiceData) {
                    $question->choices()->create([
                        'label' => $choiceData['label'],
                        'is_correct' => $choiceData['is_correct'],
                    ]);
                }
            }

            $quiz->load('questions.choices');

            return $quiz;
        });
    }
}
