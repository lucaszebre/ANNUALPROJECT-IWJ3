<?php

namespace App\Http\Requests;

use App\Models\Lesson;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class QuizRequest extends FormRequest
{
    public function authorize(): bool
    {
        $lesson = $this->route('lesson');
        $user = $this->user();

        return $lesson instanceof Lesson
            && $user !== null
            && $user->can('update', $lesson);
    }

    public function rules(): array
    {
        return [
            'pass_threshold_percent' => [
                'required',
                'integer',
                'between:1,100',
            ],

            'questions' => [
                'required',
                'array',
                'min:1',
            ],

            'questions.*' => [
                'required',
                'array:prompt,multiple,choices',
            ],

            'questions.*.prompt' => [
                'required',
                'string',
                'max:2000',
            ],

            'questions.*.multiple' => [
                'required',
                'boolean',
            ],

            'questions.*.choices' => [
                'required',
                'array',
                'min:2',
            ],

            'questions.*.choices.*' => [
                'required',
                'array:label,is_correct',
            ],

            'questions.*.choices.*.label' => [
                'required',
                'string',
                'max:255',
            ],

            'questions.*.choices.*.is_correct' => [
                'required',
                'boolean',
            ],
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $questions = $this->input('questions', []);

                if (! is_array($questions)) {
                    return;
                }

                foreach ($questions as $index => $question) {
                    if (! is_array($question)) {
                        continue;
                    }

                    $choices = $question['choices'] ?? [];

                    if (! is_array($choices)) {
                        continue;
                    }

                    $correctCount = collect($choices)
                        ->filter(fn ($choice) => is_array($choice)
                            && filter_var(
                                $choice['is_correct'] ?? false,
                                FILTER_VALIDATE_BOOLEAN,
                            ))
                        ->count();

                    $multiple = filter_var(
                        $question['multiple'] ?? false,
                        FILTER_VALIDATE_BOOLEAN,
                    );

                    if ($correctCount === 0) {
                        $validator->errors()->add(
                            "questions.$index.choices",
                            'Sélectionnez au moins une réponse correcte.',
                        );
                    } elseif (! $multiple && $correctCount > 1) {
                        $validator->errors()->add(
                            "questions.$index.choices",
                            'Une question à réponse unique ne peut avoir qu’une seule bonne réponse.',
                        );
                    }
                }
            },
        ];
    }
}
