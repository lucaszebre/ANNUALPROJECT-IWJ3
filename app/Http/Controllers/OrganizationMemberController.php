<?php

namespace App\Http\Controllers;

use App\Enums\MemberRole;
use App\Models\Invitation;
use App\Models\Membership;
use App\Support\CurrentOrganization;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/**
 * The members of the current organisation and its pending invitations, for its admins.
 * Changing roles and deactivating users come with the admin panel (#41).
 */
class OrganizationMemberController extends Controller
{
    public function index(CurrentOrganization $organization): View
    {
        Gate::authorize('create', Invitation::class);

        return view('organizations.members', [
            // memberships is not scoped (data model 4.1): filter it explicitly.
            'memberships' => Membership::query()
                ->with('user')
                ->where('organization_id', $organization->id())
                ->get()
                ->sortBy(fn (Membership $membership) => mb_strtolower($membership->user->name)),
            'invitations' => Invitation::query()->pending()->latest()->get(),
            'roles' => collect(MemberRole::cases())
                ->mapWithKeys(fn (MemberRole $role) => [$role->value => $role->label()])
                ->all(),
        ]);
    }
}
