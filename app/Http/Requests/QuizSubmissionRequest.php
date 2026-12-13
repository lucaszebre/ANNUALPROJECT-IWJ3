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

        if (
            $lesson->organization_id !==
            $this->session()->get('current_organization_id')
        ) {
            return false;
        }

        $course = $lesson->course;

        if ($course === null || ! $lesson->quiz()->exists()) {
            return false;
        }

        // L'utilisateur doit avoir le droit de consulter cette leçon.
        if (! Gate::allows('view', $lesson)) {
            return false;
        }

        // Un étudiant doit être inscrit et respecter les prérequis.
        if ($user->roleIn($course->organization_id) === MemberRole::Student) {
            if (! $course->students()->whereKey($user->getKey())->exists()) {
                return false;
            }

            $course->loadMissing('lessons');

            return (new CourseProgress($course, $user))
                ->isUnlocked($lesson);
        }

        // Les enseignants autorisés à consulter le cours peuvent tester le quiz.
        // Leur progression ne sera pas enregistrée s'ils ne sont pas inscrits.
        return true;
    }

    public function rules(): array
    {
        return [
            'answers' => ['required', 'array'],
            'answers.*' => ['required', 'array', 'min:1'],
            'answers.*.*' => ['required', 'uuid', 'distinct'],
        ];
    }
}
