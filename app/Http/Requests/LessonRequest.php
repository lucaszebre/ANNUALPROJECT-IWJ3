<?php

namespace App\Http\Requests;

use App\Models\Course;
use App\Models\Lesson;
use Illuminate\Foundation\Http\FormRequest;

class LessonRequest extends FormRequest
{
    /**
     * Whoever edits the course edits its lessons (owner, or admin of the organization).
     */
    public function authorize(): bool
    {
        /** @var Lesson|null $lesson */
        $lesson = $this->route('lesson');

        return $lesson
            ? $this->user()->can('update', $lesson)
            : $this->user()->can('create', [Lesson::class, $this->route('course')]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:120'],
            'content' => ['nullable', 'string', 'max:50000'],
        ];
    }
}
