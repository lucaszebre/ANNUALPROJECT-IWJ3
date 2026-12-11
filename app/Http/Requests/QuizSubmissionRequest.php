<?php

namespace App\Http\Requests;

use App\Enums\MemberRole;
use App\Models\Lesson;
use App\Support\CourseProgress;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

class QuizSubmissionRequest extends FormRequest
{
    public function authorize(): bool
    {
        $lesson = $this->route('lesson');
        $user = $this->user();

        if (! $lesson instanceof Lesson || $user === null) {
            return false;
        }

        if ($lesson->organization_id !== $this->session()->get('current_organization_id')) {
            return false;
        }

        $course = $lesson->course;

        if ($course === null || ! $lesson->quiz()->exists()) {
            return false;
        }

        if (! Gate::allows('view', $lesson)) {
            return false;
        }

        $isEnrolledStudent = $user->roleIn($course->organization_id) === MemberRole::Student
            && $course->students()->whereKey($user->getKey())->exists();

        $isCourseOwner = $user->roleIn($course->organization_id) === MemberRole::Teacher
            && $course->owner_id === $user->getKey();

        if (! $isEnrolledStudent && ! $isCourseOwner) {
            return false;
        }

        $course->loadMissing('lessons');

        return (new CourseProgress($course, $user))->isUnlocked($lesson);
    }

    public function rules(): array
    {
        return [
            'answers' => [
                'required',
                'array',
            ],

            'answers.*' => [
                'required',
                'array',
                'min:1',
            ],

            'answers.*.*' => [
                'required',
                'uuid',
                'distinct',
            ],
        ];
    }
}
