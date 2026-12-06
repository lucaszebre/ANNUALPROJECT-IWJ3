<?php

namespace App\Policies;

use App\Enums\CourseStatus;
use App\Enums\MemberRole;
use App\Models\Course;
use App\Models\User;
use App\Support\CurrentOrganization;

class CoursePolicy
{
    public function viewAny(User $user): bool
    {
        $organizationId = $this->currentOrganizationId();

        return $organizationId !== null && $user->roleIn($organizationId) !== null;
    }

    public function view(User $user, Course $course): bool
    {
        $role = $this->roleInCurrentOrganization($user, $course);

        if ($role === null) {
            return false;
        }

        if ($role === MemberRole::Admin
            || ($role === MemberRole::Teacher && $course->owner_id === $user->getKey())) {
            return true;
        }

        return $role === MemberRole::Student
            && $course->status === CourseStatus::Published
            && $course->students()->whereKey($user->getKey())->exists();
    }

    public function create(User $user): bool
    {
        $organizationId = $this->currentOrganizationId();

        return $organizationId !== null
            && in_array($user->roleIn($organizationId), [MemberRole::Teacher, MemberRole::Admin], true);
    }

    public function update(User $user, Course $course): bool
    {
        return $this->canManageCourse($user, $course);
    }

    public function delete(User $user, Course $course): bool
    {
        return $this->canManageCourse($user, $course);
    }

    public function restore(User $user, Course $course): bool
    {
        return $this->canManageCourse($user, $course);
    }

    public function forceDelete(User $user, Course $course): bool
    {
        return $this->canManageCourse($user, $course);
    }

    public function canManageCourse(User $user, Course $course): bool
    {
        $role = $this->roleInCurrentOrganization($user, $course);

        return $role === MemberRole::Admin
            || ($role === MemberRole::Teacher && $course->owner_id === $user->getKey());
    }

    public function canAccessCourse(User $user, Course $course): bool
    {
        return $this->view($user, $course);
    }

    public function roleInCurrentOrganization(User $user, Course $course): ?MemberRole
    {
        $organizationId = $this->currentOrganizationId();

        if ($organizationId === null || $course->organization_id !== $organizationId) {
            return null;
        }

        return $user->roleIn($organizationId);
    }

    private function currentOrganizationId(): ?string
    {
        return app(CurrentOrganization::class)->id();
    }
}
