<?php

namespace App\Support;

use App\Enums\SubmissionStatus;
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
            // A run the sandbox could not carry out (worker down, Docker error) is our failure,
            // not the student's: it does not use the quota. The per-student rate limit
            // (sandbox.runs_per_minute) still bounds how often they can retry.
            ->where('status', '!=', SubmissionStatus::Error)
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
