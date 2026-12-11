<?php

namespace App\Http\Controllers;

use App\Actions\Quizzes\SaveQuiz;
use App\Http\Requests\QuizRequest;
use App\Models\Lesson;
use Illuminate\Http\RedirectResponse;
use App\Actions\Quizzes\SubmitQuiz;
use App\Http\Requests\QuizSubmissionRequest;

class QuizController extends Controller
{
    public function store(
        QuizRequest $request,
        Lesson $lesson,
        SaveQuiz $saveQuiz,
    ): RedirectResponse {
        $saveQuiz->handle($lesson, $request->validated());

        return redirect()
            ->route('teaching.lessons.edit', $lesson)
            ->with('status', 'Quiz créé avec succès.');
    }

    public function submit(
        QuizSubmissionRequest $request,
        Lesson $lesson,
        SubmitQuiz $submitQuiz,
    ): RedirectResponse {
        $quiz = $lesson->quiz()->firstOrFail();

        $attempt = $submitQuiz->handle(
            $quiz,
            (string) $request->user()->getKey(),
            $request->validated('answers'),
        );

        return redirect()
            ->route('lessons.show', $lesson)
            ->with('quiz_result', [
                'score' => $attempt->score_percent,
                'passed' => $attempt->passed,
            ]);
    }

}
