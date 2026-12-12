<?php

namespace App\Http\Controllers;

use App\Actions\Organizations\AcceptInvitation;
use App\Enums\MemberRole;
use App\Models\Invitation;
use App\Models\Membership;
use App\Models\Scopes\OrganizationScope;
use App\Notifications\OrganizationInvitation;
use App\Support\CurrentOrganization;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Throwable;

/**
 * Invitations into an organisation (#79): an admin sends one, the invited person opens the
 * signed link and accepts it while signed in with the invited email.
 */
class InvitationController extends Controller
{
    public function store(Request $request, CurrentOrganization $organization): RedirectResponse
    {
        Gate::authorize('create', Invitation::class);

        $validated = $request->validate([
            'email' => ['required', 'string', 'email', 'max:255'],
            'role' => ['required', Rule::enum(MemberRole::class)],
        ]);
        $email = mb_strtolower(trim($validated['email']));

        $alreadyMember = Membership::query()
            ->where('organization_id', $organization->id())
            ->whereHas('user', fn ($query) => $query->whereRaw('lower(email) = ?', [$email]))
            ->exists();

        if ($alreadyMember) {
            return back()
                ->withInput()
                ->withErrors(['email' => __('organizations.already_member')]);
        }

        // One open invitation per address: a new one replaces the previous link.
        Invitation::query()->whereNull('accepted_at')->where('email', $email)->delete();

        // The organisation is filled in by BelongsToOrganization: it is always the current one.
        $invitation = Invitation::query()->create([
            'email' => $email,
            'role' => $validated['role'],
            'invited_by' => $request->user()->getKey(),
            'expires_at' => now()->addDays(Invitation::VALID_FOR_DAYS),
        ]);

        $toast = ['type' => 'success', 'message' => "Invitation envoyée à {$email}."];

        try {
            Notification::route('mail', $email)->notify(new OrganizationInvitation($invitation));
        } catch (Throwable $exception) {
            report($exception);
            $toast = ['type' => 'warning', 'message' => 'L’email n’a pas pu être envoyé : copiez le lien de l’invitation et transmettez-le vous-même.'];
        }

        return redirect()->route('organization.members')->with('toast', $toast);
    }

    public function destroy(Invitation $invitation): RedirectResponse
    {
        Gate::authorize('delete', $invitation);

        $invitation->delete();

        return redirect()
            ->route('organization.members')
            ->with('toast', "Invitation de {$invitation->email} annulée.");
    }

    public function show(Request $request, string $invitation): View
    {
        // Not a member yet, so outside the organisation scope. A revoked invitation is gone: 404.
        $invitation = Invitation::withoutGlobalScope(OrganizationScope::class)
            ->with('organization')
            ->findOrFail($invitation);

        return view('invitations.show', [
            'invitation' => $invitation,
            'state' => match (true) {
                $invitation->isAccepted() => 'used',
                $invitation->isExpired() => 'expired',
                ! $invitation->isFor($request->user()) => 'other-email',
                default => 'pending',
            },
        ]);
    }

    public function accept(Request $request, string $invitation, AcceptInvitation $acceptInvitation): RedirectResponse
    {
        $accepted = $acceptInvitation->handle($invitation, $request->user());

        $request->session()->put('current_organization_id', $accepted->organization_id);
        $request->session()->regenerateToken();

        return redirect()
            ->route('dashboard')
            ->with('toast', "Bienvenue dans {$accepted->organization->name} !");
    }
}
