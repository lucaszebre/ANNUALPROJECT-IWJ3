<?php

namespace App\Policies;

use App\Enums\MemberRole;
use App\Models\Membership;
use App\Models\User;
use App\Support\CurrentOrganization;

/**
 * Admin panel (#41): the admins of the current organisation manage its members.
 *
 * An admin cannot change their own role or suspend themselves. That also keeps at least one
 * active admin in every organisation: the admin acting is always one of them.
 */
class MembershipPolicy
{
    public function update(User $user, Membership $membership): bool
    {
        $organizationId = app(CurrentOrganization::class)->id();

        return $organizationId !== null
            && $membership->organization_id === $organizationId
            && $membership->user_id !== $user->getKey()
            && $user->roleIn($organizationId) === MemberRole::Admin;
    }
}
