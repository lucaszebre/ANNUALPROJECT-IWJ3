<?php

namespace App\Models;

use App\Enums\MemberRole;
use App\Models\Concerns\BelongsToOrganization;
use Database\Factories\InvitationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\URL;

/**
 * An invitation to join an organisation with a role (#79). Scoped to the current organisation
 * like the other tenant models: the invited person is not a member yet, so the invitation
 * pages read it with `withoutGlobalScope(OrganizationScope::class)`.
 *
 * @property MemberRole $role
 * @property-read Organization $organization
 * @property-read User|null $inviter
 * @property Carbon $expires_at
 * @property Carbon|null $accepted_at
 */
#[Fillable(['organization_id', 'email', 'role', 'invited_by', 'expires_at'])]
class Invitation extends Model
{
    /** @use HasFactory<InvitationFactory> */
    use BelongsToOrganization, HasFactory, HasUuids;

    public const VALID_FOR_DAYS = 7;

    public function inviter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'invited_by');
    }

    /**
     * @param  Builder<Invitation>  $query
     */
    public function scopePending(Builder $query): void
    {
        $query->whereNull('accepted_at')->where('expires_at', '>', now());
    }

    public function isAccepted(): bool
    {
        return $this->accepted_at !== null;
    }

    public function isExpired(): bool
    {
        return $this->expires_at->isPast();
    }

    /**
     * Whether the signed-in user is the person invited (emails are stored in lower case).
     */
    public function isFor(User $user): bool
    {
        return mb_strtolower($user->email) === $this->email;
    }

    /**
     * The link sent by email. The signature stops anyone from swapping the id; the expiry and
     * single use are checked against the row, so they cannot be bypassed by editing the URL.
     */
    public function url(): string
    {
        return URL::signedRoute('invitations.show', ['invitation' => $this->getKey()]);
    }

    protected function casts(): array
    {
        return [
            'role' => MemberRole::class,
            'expires_at' => 'datetime',
            'accepted_at' => 'datetime',
        ];
    }
}
