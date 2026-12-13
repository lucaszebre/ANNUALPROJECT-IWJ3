<?php

namespace App\Http\Controllers\Admin;

use App\Enums\CourseStatus;
use App\Enums\MemberRole;
use App\Http\Controllers\Controller;
use App\Models\Comment;
use App\Models\Course;
use App\Models\Membership;
use App\Models\Organization;
use App\Support\CodeRunQuota;
use App\Support\CurrentOrganization;
use App\Support\VideoStorageQuota;
use Illuminate\View\View;

/**
 * Admin panel home (#41): key figures of the organisation and its quotas.
 * The routes of the panel check the `administer` gate.
 */
class OverviewController extends Controller
{
    public function __invoke(CurrentOrganization $current, VideoStorageQuota $videoStorage, CodeRunQuota $codeRuns): View
    {
        // memberships is not scoped (data model 4.1): filter it explicitly.
        $memberships = Membership::query()->where('organization_id', $current->id());

        $roles = (clone $memberships)->whereNull('suspended_at')
            ->selectRaw('role, count(*) as total')->groupBy('role')->pluck('total', 'role');

        $courses = Course::query()->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');

        $organization = Organization::findOrFail($current->id());

        return view('admin.overview', [
            'organization' => $organization,
            'videoStorageUsed' => $videoStorage->used($organization),
            'codeRunsUsed' => $codeRuns->used($organization),
            'members' => collect(MemberRole::cases())
                ->mapWithKeys(fn (MemberRole $role) => [$role->label() => (int) ($roles[$role->value] ?? 0)]),
            'suspendedCount' => (clone $memberships)->whereNotNull('suspended_at')->count(),
            'publishedCount' => (int) ($courses[CourseStatus::Published->value] ?? 0),
            'draftCount' => (int) ($courses[CourseStatus::Draft->value] ?? 0),
            'moderationCount' => Comment::query()->whereHas('lesson.course')->awaitingModeration()->count(),
        ]);
    }
}
