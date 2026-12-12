
<?php

namespace App\Actions\Quizzes;

use App\Models\Quiz;
use App\Models\QuizAttempt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SubmitQuiz
{
    /**
     * @param  array<string, array<int, string>>  $answers
     */
    public function handle(Quiz $quiz, string $userId, array $answers): QuizAttempt
    {
        return DB::transaction(function () use ($quiz, $userId, $answers): QuizAttempt {
            $quiz = Quiz::query()
                ->whereKey($quiz->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($quiz->attempts()
                ->where('user_id', $userId)
                ->where('passed', true)
                ->exists()) {
                throw ValidationException::withMessages([
                    'quiz' => 'Vous avez déjà réussi ce quiz.',
                ]);
            }

            $quiz->loadMissing('questions.choices');

            $questions = $quiz->questions;

            if ($questions->isEmpty()) {
                throw ValidationException::withMessages([
                    'quiz' => 'Ce quiz ne contient aucune question.',
                ]);
            }

            $questionIds = $questions->pluck('id')->all();

            if (array_diff(array_keys($answers), $questionIds)) {
                throw ValidationException::withMessages([
                    'answers' => 'Certaines réponses ne correspondent pas à ce quiz.',
                ]);
            }

            $correctQuestions = 0;
            $selectedChoiceIds = [];

            foreach ($questions as $question) {
                $selectedIds = $answers[$question->id] ?? [];

                if ($selectedIds === []) {
                    throw ValidationException::withMessages([
                        'answers' => 'Veuillez répondre à toutes les questions.',
                    ]);
                }

                $selectedIds = array_values(array_unique($selectedIds));

                $validChoiceIds = $question->choices
                    ->pluck('id')
                    ->all();

                if (array_diff($selectedIds, $validChoiceIds)) {
                    throw ValidationException::withMessages([
                        'answers' => 'Une réponse sélectionnée est invalide.',
                    ]);
                }

                if (! $question->multiple && count($selectedIds) > 1) {
                    throw ValidationException::withMessages([
                        'answers' => 'Une seule réponse est autorisée pour cette question.',
                    ]);
                }

                $correctIds = $question->choices
                    ->where('is_correct', true)
                    ->pluck('id')
                    ->sort()
                    ->values()
                    ->all();

                $selectedSorted = collect($selectedIds)
                    ->sort()
                    ->values()
                    ->all();

                if ($selectedSorted === $correctIds) {
                    $correctQuestions++;
                }

                $selectedChoiceIds = array_merge(
                    $selectedChoiceIds,
                    $selectedIds,
                );
            }

            $totalQuestions = $questions->count();
            $threshold = $quiz->pass_threshold_percent;

            // Compare exact values before rounding.
            $passed = ($correctQuestions * 100) >= ($threshold * $totalQuestions);

            // Round only the score stored for display.
            $score = (int) round(
                ($correctQuestions / $totalQuestions) * 100
            );

            $attempt = QuizAttempt::create([
                'organization_id' => $quiz->organization_id,
                'quiz_id' => $quiz->id,
                'user_id' => $userId,
                'score_percent' => $score,
                'passed' => $passed,
            ]);

            $attempt->choices()->sync($selectedChoiceIds);

            return $attempt;
        });
    }
}
