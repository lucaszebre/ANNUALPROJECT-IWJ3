<?php

use App\Models\Membership;
use App\Models\Organization;
use App\Models\User;

beforeEach(function () {
    $this->organization = Organization::factory()->create();
    $this->withSession(['current_organization_id' => $this->organization->id]);
});

function dashboardMember(Organization $organization, ?string $role = null): User
{
    $user = User::factory()->create();
    $factory = Membership::factory()->for($organization)->for($user);
    ($role === null ? $factory : $factory->{$role}())->create();

    return $user;
}

it('sends a student to their learning page', function () {
    $this->actingAs(dashboardMember($this->organization))
        ->get(route('dashboard'))
        ->assertRedirect(route('learning'));
});

it('sends a teacher to their courses', function () {
    $this->actingAs(dashboardMember($this->organization, 'teacher'))
        ->get(route('dashboard'))
        ->assertRedirect(route('teaching'));
});

it('sends an admin to the courses of the organisation', function () {
    $this->actingAs(dashboardMember($this->organization, 'admin'))
        ->get(route('dashboard'))
        ->assertRedirect(route('teaching'));
});

it('sends a guest to the login page', function () {
    $this->get(route('dashboard'))->assertRedirect(route('login'));
});
