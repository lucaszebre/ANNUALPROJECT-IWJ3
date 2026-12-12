<?php

namespace App\Policies;

use App\Enums\MemberRole;
use App\Models\Invitation;
use App\Models\User;
use App\Support\CurrentOrganization;

/**
 * Only the admins of the current organisation invite people into it or revoke invitations.
 */
class InvitationPolicy
{
    public function create(User $user): bool
    {
        return $this->isAdminOfCurrentOrganization($user);
    }

    public function delete(User $user, Invitation $invitation): bool
    {
        return $invitation->organization_id === app(CurrentOrganization::class)->id()
            && $this->isAdminOfCurrentOrganization($user);
    }

    private function isAdminOfCurrentOrganization(User $user): bool
    {
        $organizationId = app(CurrentOrganization::class)->id();

        return $organizationId !== null && $user->roleIn($organizationId) === MemberRole::Admin;
    }
}
