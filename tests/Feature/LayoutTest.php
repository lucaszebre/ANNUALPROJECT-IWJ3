<?php

use App\Models\Membership;
use App\Models\Organization;
use App\Models\User;

it('shows the visitor header with sign-in actions', function () {
    $this->get(route('design-system'))
        ->assertOk()
        ->assertSee('CodeCampus')
        ->assertSee('Connexion')
        ->assertSee('Créer un compte')
        ->assertDontSee('Mon compte');
});

it('shows the student header with the organisation and the account menu', function () {
    $user = User::factory()->create(['name' => 'Camille Dupont']);
    Membership::factory()->for(Organization::factory()->create(['name' => 'École du Web']))->for($user)->create();

    $this->actingAs($user)\n        ->withSession(['current_organization_id' => $user->memberships()->first()->organization_id])\n        ->get(route('design-system'))
        ->assertOk()
        ->assertSee('Mes apprentissages')
        ->assertSee('École du Web')
        ->assertSee('École du Web · Étudiant')
        ->assertSee('Mon compte')
        ->assertDontSee('Créer un compte')
        ->assertDontSee('Mes cours');
});

it('shows the selected organisation rather than the first membership', function () {\n    $user = User::factory()->create();\n    $first = Organization::factory()->create(['name' => 'Organisation A']);\n    $selected = Organization::factory()->create(['name' => 'Organisation B']);\n    Membership::factory()->for($first)->for($user)->create();\n    Membership::factory()->for($selected)->for($user)->create();\n\n    $this->actingAs($user)->withSession(['current_organization_id' => $selected->id])\n        ->get(route('design-system'))\n        ->assertOk()\n        ->assertSee('Organisation B')\n        ->assertDontSee('Organisation A');\n});\n\nit('adds the teaching link for teachers', function () {
    $user = User::factory()->create();
    $membership = Membership::factory()->teacher()->for($user)->create();

    $this->actingAs($user)
        ->withSession(['current_organization_id' => $membership->organization_id])
        ->get(route('design-system'))
        ->assertOk()
        ->assertSee('Mes cours')
        ->assertDontSee('Administration');
});
