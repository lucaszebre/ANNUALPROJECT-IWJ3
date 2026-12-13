<?php

namespace App\Http\Requests;

use App\Models\Course;
use Illuminate\Foundation\Http\FormRequest;

class ReorderLessonsRequest extends FormRequest
{
    public function authorize(): bool
    {
        /** @var Course $course */
        $course = $this->route('course');

        return $this->user()->can('update', $course);
    }

    /**
     * The shape only; ReorderLessons checks that the ids are exactly the course's lessons.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'lessons' => ['required', 'array'],
            'lessons.*' => ['required', 'uuid', 'distinct'],
        ];
    }
}
