<?php

namespace App\Policies;

use App\Enums\MemberRole;
use App\Models\Category;
use App\Models\User;
use App\Support\CurrentOrganization;

/**
 * Categories belong to an organization and only its admins manage them.
 */
class CategoryPolicy
{
    public function create(User $user): bool
    {
        $organizationId = app(CurrentOrganization::class)->id();

        return $organizationId !== null && $this->isAdmin($user, $organizationId);
    }

    public function update(User $user, Category $category): bool
    {
        return $this->isAdmin($user, $category->organization_id);
    }

    public function delete(User $user, Category $category): bool
    {
        return $this->isAdmin($user, $category->organization_id);
    }

    private function isAdmin(User $user, string $organizationId): bool
    {
        return $user->roleIn($organizationId) === MemberRole::Admin;
    }
}
