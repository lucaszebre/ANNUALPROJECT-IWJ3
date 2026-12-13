<?php

namespace App\Models;

use App\Enums\MemberRole;
use Database\Factories\MembershipFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Support\Carbon;

/**
 * The link between a user and an organisation, with the user's role in it.
 * Not limited to the current organisation: the profile and the role checks read all of a
 * user's memberships.
 *
 * @property MemberRole $role
 * @property-read User $user
 * @property-read Organization $organization
 * @property Carbon|null $suspended_at set when an admin suspends the member
 */
#[Fillable(['organization_id', 'user_id', 'role', 'suspended_at'])]
class Membership extends Pivot
{
    /** @use HasFactory<MembershipFactory> */
    use HasFactory, HasUuids;

    protected $table = 'memberships';

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isSuspended(): bool
    {
        return $this->suspended_at !== null;
    }

    protected function casts(): array
    {
        return [
            'role' => MemberRole::class,
            'suspended_at' => 'datetime',
        ];
    }
}
