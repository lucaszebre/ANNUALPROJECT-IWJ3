<?php

namespace App\Http\Controllers;

use App\Actions\Organizations\CreateOrganization;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Any signed-in user can create an organisation and becomes its admin (#79).
 */
class OrganizationController extends Controller
{
    public function create(): View
    {
        return view('organizations.create');
    }

    public function store(Request $request, CreateOrganization $createOrganization): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:100'],
        ]);

        $organization = $createOrganization->handle($request->user(), trim($validated['name']));

        $request->session()->put('current_organization_id', $organization->getKey());
        $request->session()->regenerateToken();

        return redirect()
            ->route('organization.members')
            ->with('toast', "Organisation « {$organization->name} » créée. Invitez vos enseignants et vos étudiants.");
    }
}
