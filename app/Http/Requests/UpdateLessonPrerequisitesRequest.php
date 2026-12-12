<?php

namespace App\Http\Requests;

use App\Models\Lesson;
use Illuminate\Foundation\Http\FormRequest;

class UpdateLessonPrerequisitesRequest extends FormRequest
{
    public function authorize(): bool
    {
        /** @var Lesson $lesson */
        $lesson = $this->route('lesson');

        return $this->user()->can('update', $lesson->course);
    }

    /**
     * An HTML form sends nothing when every box is unticked: that means "no prerequisites".
     * A JSON client still has to send the key (present).
     */
    protected function prepareForValidation(): void
    {
        if (! $this->isJson() && ! $this->has('prerequisite_ids')) {
            $this->merge(['prerequisite_ids' => []]);
        }
    }

    /**
     * Same course, no self-reference and no cycle are checked by PrerequisiteGraph, in the
     * transaction that saves the edges.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'prerequisite_ids' => ['present', 'array', 'max:50'],
            'prerequisite_ids.*' => ['required', 'uuid', 'distinct'],
        ];
    }
}
