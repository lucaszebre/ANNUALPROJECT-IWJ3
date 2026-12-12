<?php

namespace App\Support;

use App\Models\Organization;
use App\Models\Submission;

/**
 * Each organisation may run student code a limited number of times per calendar month
 * (organizations.code_runs_quota_monthly). One submission counts as one run, whatever
 * its number of tests.
 */
final class CodeRunQuota
{
    public function used(Organization $organization): int
    {
        return Submission::query()
            ->withoutGlobalScopes()
            ->where('organization_id', $organization->id)
            ->where('created_at', '>=', now()->startOfMonth())
            ->count();
    }

    public function remaining(Organization $organization): int
    {
        return max(0, $organization->code_runs_quota_monthly - $this->used($organization));
    }

    public function isExhausted(Organization $organization): bool
    {
        return $this->remaining($organization) === 0;
    }
}
