<?php

namespace App\Actions\Organizations;

use App\Models\Invitation;
use App\Models\Membership;
use App\Models\Scopes\OrganizationScope;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Adds the invited user to the organisation of the invitation, with its role (#79).
 * The organisation and the role come from the row, never from the request. The row is locked,
 * so the same link cannot be used twice at the same time.
 */
class AcceptInvitation
{
    public function handle(string $invitationId, User $user): Invitation
    {
        return DB::transaction(function () use ($invitationId, $user): Invitation {
            // The user is not a member of the organisation yet: its scope would hide the row.
            $invitation = Invitation::withoutGlobalScope(OrganizationScope::class)
                ->whereKey($invitationId)
                ->lockForUpdate()
                ->firstOrFail();

            $error = match (true) {
                $invitation->isAccepted() => __('organizations.invitation_used'),
                $invitation->isExpired() => __('organizations.invitation_expired'),
                ! $invitation->isFor($user) => __('organizations.invitation_other_email', ['email' => $invitation->email]),
                default => null,
            };

            if ($error !== null) {
                throw ValidationException::withMessages(['invitation' => $error]);
            }

            // Someone who is already a member keeps their role.
            Membership::query()->firstOrCreate(
                ['organization_id' => $invitation->organization_id, 'user_id' => $user->getKey()],
                ['role' => $invitation->role],
            );

            $invitation->forceFill(['accepted_at' => now()])->save();

            return $invitation;
        });
    }
}
