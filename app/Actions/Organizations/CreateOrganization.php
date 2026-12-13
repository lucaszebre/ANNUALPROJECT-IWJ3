<?php

namespace App\Actions\Organizations;

use App\Enums\MemberRole;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Creates an organisation; its creator becomes its admin (#79). The quotas keep their
 * defaults: only the name comes from the form.
 */
class CreateOrganization
{
    public function handle(User $user, string $name): Organization
    {
        return DB::transaction(function () use ($user, $name): Organization {
            $organization = new Organization(['name' => $name]);
            $organization->slug = $this->uniqueSlug($name);
            $organization->save();

            Membership::query()->create([
                'organization_id' => $organization->getKey(),
                'user_id' => $user->getKey(),
                'role' => MemberRole::Admin,
            ]);

            return $organization;
        });
    }

    private function uniqueSlug(string $name): string
    {
        $base = Str::limit(Str::slug($name), 60, '') ?: 'organisation';
        $slug = $base;

        for ($suffix = 2; Organization::query()->where('slug', $slug)->exists(); $suffix++) {
            $slug = "{$base}-{$suffix}";
        }

        return $slug;
    }
}
