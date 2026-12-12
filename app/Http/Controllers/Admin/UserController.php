<?php

namespace App\Http\Controllers\Admin;

use App\Enums\MemberRole;
use App\Http\Controllers\Controller;
use App\Models\Membership;
use App\Support\CurrentOrganization;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Admin panel (#41): the members of the organisation, their role and their suspension.
 * A suspended member keeps their account and their data, but can no longer open the
 * organisation (User::organizations() and User::roleIn() skip the membership).
 */
class UserController extends Controller
{
    public function index(Request $request, CurrentOrganization $current): View
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'role' => ['nullable', Rule::enum(MemberRole::class)],
            'status' => ['nullable', Rule::in(['active', 'suspended'])],
        ]);

        $search = trim($filters['q'] ?? '');

        $memberships = $this->memberships($current)
            ->select('memberships.*')
            ->join('users', 'users.id', '=', 'memberships.user_id')
            // Courses are scoped to the current organisation: the count is the courses they teach here.
            ->with(['user' => fn ($query) => $query->withCount('ownedCourses')])
            ->when($search !== '', function (Builder $query) use ($search): void {
                $like = '%'.addcslashes(mb_strtolower($search), '%_\\').'%';
                $query->where(fn (Builder $q) => $q
                    ->whereRaw('lower(users.name) like ?', [$like])
                    ->orWhereRaw('lower(users.email) like ?', [$like]));
            })
            ->when($filters['role'] ?? null, fn (Builder $query, string $role) => $query->where('memberships.role', $role))
            ->when(($filters['status'] ?? null) === 'active', fn (Builder $query) => $query->whereNull('memberships.suspended_at'))
            ->when(($filters['status'] ?? null) === 'suspended', fn (Builder $query) => $query->whereNotNull('memberships.suspended_at'))
            ->orderBy('users.name')
            ->paginate(20)
            ->withQueryString();

        return view('admin.users', [
            'memberships' => $memberships,
            'filters' => $filters,
            'roles' => $this->roles(),
        ]);
    }

    public function updateRole(Request $request, CurrentOrganization $current, string $membership): RedirectResponse
    {
        $membership = $this->findMembership($current, $membership);
        Gate::authorize('update', $membership);

        $validated = $request->validate(['role' => ['required', Rule::enum(MemberRole::class)]]);
        $membership->update(['role' => $validated['role']]);

        $message = "{$membership->user->name} est maintenant {$membership->role->label()}.";

        // A student cannot edit courses: theirs are left to the admins (CoursePolicy::canManageCourse).
        $courses = $membership->user->ownedCourses()->count();
        if ($membership->role === MemberRole::Student && $courses > 0) {
            $message .= ' '.trans_choice('Son cours ne peut plus être modifié|Ses :count cours ne peuvent plus être modifiés', $courses)
                .' que par un administrateur.';

            return back()->with('toast', ['type' => 'warning', 'message' => $message]);
        }

        return back()->with('toast', $message);
    }

    public function suspend(CurrentOrganization $current, string $membership): RedirectResponse
    {
        $membership = $this->findMembership($current, $membership);
        Gate::authorize('update', $membership);

        if (! $membership->isSuspended()) {
            $membership->update(['suspended_at' => now()]);
        }

        return back()->with('toast', "Compte de {$membership->user->name} suspendu.");
    }

    public function reactivate(CurrentOrganization $current, string $membership): RedirectResponse
    {
        $membership = $this->findMembership($current, $membership);
        Gate::authorize('update', $membership);

        $membership->update(['suspended_at' => null]);

        return back()->with('toast', "Compte de {$membership->user->name} réactivé.");
    }

    /**
     * memberships is not scoped (data model 4.1): a membership of another organisation is a 404.
     *
     * @return Builder<Membership>
     */
    private function memberships(CurrentOrganization $current): Builder
    {
        return Membership::query()->where('memberships.organization_id', $current->id());
    }

    private function findMembership(CurrentOrganization $current, string $id): Membership
    {
        return $this->memberships($current)->with('user')->findOrFail($id);
    }

    /** @return array<string, string> */
    private function roles(): array
    {
        return collect(MemberRole::cases())
            ->mapWithKeys(fn (MemberRole $role) => [$role->value => $role->label()])
            ->all();
    }
}
