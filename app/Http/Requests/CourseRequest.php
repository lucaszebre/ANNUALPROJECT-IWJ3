<?php

namespace App\Http\Requests;

use App\Enums\CourseLevel;
use App\Enums\CoverTone;
use App\Enums\MemberRole;
use App\Models\Course;
use App\Support\CurrentOrganization;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CourseRequest extends FormRequest
{
    public function authorize(): bool
    {
        /** @var Course|null $course */
        $course = $this->route('course');

        if ($course) {
            return $this->user()->can('update', $course);
        }

        // TODO once #83 is merged: return $this->user()->can('create', Course::class);
        $organizationId = app(CurrentOrganization::class)->id();

        return $organizationId !== null
            && in_array($this->user()->roleIn($organizationId), [MemberRole::Teacher, MemberRole::Admin], true);
    }

    /**
     * The status is not in the rules on purpose: it only changes through PublishCourse.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:5000'],
            'category_id' => ['nullable', 'uuid', app(CurrentOrganization::class)->exists('categories')],
            'level' => ['sometimes', Rule::enum(CourseLevel::class)],
            'cover_label' => ['nullable', 'string', 'max:40'],
            'cover_tone' => ['sometimes', Rule::enum(CoverTone::class)],
            'cover_code' => ['nullable', 'string', 'max:80'],
        ];
    }
}
