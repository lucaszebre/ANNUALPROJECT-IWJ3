<?php

use App\Enums\MemberRole;
use App\Models\Invitation;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\User;
use App\Notifications\OrganizationInvitation;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

beforeEach(function () {
    $this->orgA = Organization::factory()->create(['name' => 'Académie A']);
    $this->orgB = Organization::factory()->create(['name' => 'École B']);

    $this->admin = User::factory()->create();
    Membership::factory()->admin()->for($this->orgA)->for($this->admin)->create();
});

function inOrganization(User $user, Organization $organization): TestCase
{
    return test()->actingAs($user)->withSession(['current_organization_id' => $organization->id]);
}

function acceptUrl(Invitation $invitation): string
{
    return URL::signedRoute('invitations.accept', ['invitation' => $invitation->id]);
}

// Creating an organisation

it('makes the creator of an organisation its admin and selects it', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->get(route('organizations.create'))->assertOk()->assertSee('Nom de l’organisation');

    $this->actingAs($user)
        ->post(route('organizations.store'), ['name' => 'Ma super école'])
        ->assertRedirect(route('organization.members'));

    $organization = Organization::query()->where('name', 'Ma super école')->sole();

    expect($organization->slug)->toBe('ma-super-ecole')
        ->and($user->roleIn($organization->id))->toBe(MemberRole::Admin)
        ->and(session('current_organization_id'))->toBe($organization->id);
});

it('gives a new organisation a unique slug and the default quotas', function () {
    Organization::factory()->create(['slug' => 'ecole']);

    $this->actingAs(User::factory()->create())->post(route('organizations.store'), [
        'name' => 'École',
        'video_storage_quota_bytes' => 1,
        'code_runs_quota_monthly' => 1,
    ]);

    $organization = Organization::query()->where('slug', 'ecole-2')->sole();

    expect($organization->video_storage_quota_bytes)->toBe(10 * 1024 ** 3)
        ->and($organization->code_runs_quota_monthly)->toBe(1000);
});

it('lets a member of another organisation create one, and needs a name', function () {
    $member = User::factory()->create();
    Membership::factory()->for($this->orgB)->for($member)->create();

    inOrganization($member, $this->orgB)
        ->post(route('organizations.store'), ['name' => ''])
        ->assertSessionHasErrors('name');

    inOrganization($member, $this->orgB)
        ->post(route('organizations.store'), ['name' => 'Club C'])
        ->assertRedirect(route('organization.members'));

    expect($member->organizations()->count())->toBe(2);
});

it('asks visitors to sign in before creating an organisation', function () {
    $this->post(route('organizations.store'), ['name' => 'École'])->assertRedirect(route('login'));

    expect(Organization::query()->where('name', 'École')->exists())->toBeFalse();
});

// Inviting

it('lets an admin invite someone by email with a role', function () {
    Notification::fake();

    inOrganization($this->admin, $this->orgA)
        ->post(route('organization.invitations.store'), ['email' => ' Prof@Example.test ', 'role' => 'teacher'])
        ->assertRedirect(route('organization.members'));

    $invitation = Invitation::query()->sole();

    expect($invitation->organization_id)->toBe($this->orgA->id)
        ->and($invitation->email)->toBe('prof@example.test')
        ->and($invitation->role)->toBe(MemberRole::Teacher)
        ->and($invitation->invited_by)->toBe($this->admin->id)
        ->and($invitation->expires_at->isFuture())->toBeTrue();

    Notification::assertSentOnDemand(
        OrganizationInvitation::class,
        fn ($notification, $channels, $notifiable) => $notifiable->routes['mail'] === 'prof@example.test'
            && $notification->invitation->is($invitation),
    );
});

it('only lets admins see the members page and invite', function (string $role) {
    Notification::fake();
    $user = User::factory()->create();
    Membership::factory()->for($this->orgA)->for($user)->create(['role' => $role]);

    inOrganization($user, $this->orgA)->get(route('organization.members'))->assertForbidden();
    inOrganization($user, $this->orgA)
        ->post(route('organization.invitations.store'), ['email' => 'x@example.test', 'role' => 'admin'])
        ->assertForbidden();

    expect(Invitation::query()->withoutGlobalScopes()->exists())->toBeFalse();
    Notification::assertNothingSent();
})->with(['student', 'teacher']);

it('does not let an admin of A invite into B, even when sending B in the form', function () {
    Notification::fake();
    // The admin of A is a student in B.
    Membership::factory()->for($this->orgB)->for($this->admin)->create();

    inOrganization($this->admin, $this->orgB)
        ->post(route('organization.invitations.store'), ['email' => 'x@example.test', 'role' => 'admin'])
        ->assertForbidden();

    inOrganization($this->admin, $this->orgA)->post(route('organization.invitations.store'), [
        'email' => 'x@example.test',
        'role' => 'student',
        'organization_id' => $this->orgB->id,
    ]);

    expect(Invitation::query()->withoutGlobalScopes()->sole()->organization_id)->toBe($this->orgA->id);
});

it('refuses to invite an existing member and replaces an open invitation', function () {
    Notification::fake();
    $member = User::factory()->create(['email' => 'member@example.test']);
    Membership::factory()->for($this->orgA)->for($member)->create();
    $old = Invitation::factory()->for($this->orgA)->create(['email' => 'new@example.test']);

    inOrganization($this->admin, $this->orgA)
        ->post(route('organization.invitations.store'), ['email' => 'MEMBER@example.test', 'role' => 'student'])
        ->assertSessionHasErrors('email');

    inOrganization($this->admin, $this->orgA)
        ->post(route('organization.invitations.store'), ['email' => 'new@example.test', 'role' => 'teacher']);

    expect(Invitation::query()->withoutGlobalScopes()->whereKey($old->id)->exists())->toBeFalse()
        ->and(Invitation::query()->withoutGlobalScopes()->where('email', 'new@example.test')->sole()->role)->toBe(MemberRole::Teacher);
});

it('still creates the invitation when the email cannot be sent', function () {
    Notification::shouldReceive('send')->andThrow(new RuntimeException('SMTP down'));

    inOrganization($this->admin, $this->orgA)
        ->post(route('organization.invitations.store'), ['email' => 'x@example.test', 'role' => 'student'])
        ->assertRedirect(route('organization.members'))
        ->assertSessionHas('toast', fn (array $toast) => $toast['type'] === 'warning');

    expect(Invitation::query()->withoutGlobalScopes()->count())->toBe(1);
});

it('lists the members and the pending invitations with their link', function () {
    $pending = Invitation::factory()->for($this->orgA)->create(['email' => 'pending@example.test']);
    Invitation::factory()->for($this->orgA)->expired()->create(['email' => 'expired@example.test']);
    Invitation::factory()->for($this->orgB)->create(['email' => 'other-org@example.test']);

    inOrganization($this->admin, $this->orgA)->get(route('organization.members'))
        ->assertOk()
        ->assertSee($this->admin->email)
        ->assertSee('pending@example.test')
        ->assertSee($pending->url(), false)
        ->assertDontSee('expired@example.test')
        ->assertDontSee('other-org@example.test');
});

it('lets an admin revoke an invitation of their organisation only', function () {
    $own = Invitation::factory()->for($this->orgA)->create();
    $foreign = Invitation::factory()->for($this->orgB)->create();

    inOrganization($this->admin, $this->orgA)
        ->delete(route('organization.invitations.destroy', $foreign->id))
        ->assertNotFound();
    inOrganization($this->admin, $this->orgA)
        ->delete(route('organization.invitations.destroy', $own->id))
        ->assertRedirect(route('organization.members'));

    expect(Invitation::query()->withoutGlobalScopes()->pluck('id')->all())->toBe([$foreign->id]);

    // The revoked link no longer works.
    $invited = User::factory()->create(['email' => $own->email]);
    $this->actingAs($invited)->get($own->url())->assertNotFound();
});

// Accepting

it('adds the invited user with the role of the invitation and selects the organisation', function () {
    $invitation = Invitation::factory()->for($this->orgA)->create(['email' => 'prof@example.test', 'role' => MemberRole::Teacher]);
    $user = User::factory()->create(['email' => 'prof@example.test']);

    $this->actingAs($user)->get($invitation->url())
        ->assertOk()
        ->assertSee('Rejoindre Académie A')
        ->assertSee('Accepter l’invitation');

    $this->actingAs($user)->post(acceptUrl($invitation), ['role' => 'admin', 'organization_id' => $this->orgB->id])
        ->assertRedirect(route('dashboard'))
        ->assertSessionHas('current_organization_id', $this->orgA->id);

    expect($user->roleIn($this->orgA->id))->toBe(MemberRole::Teacher)
        ->and($user->roleIn($this->orgB->id))->toBeNull()
        ->and($invitation->fresh()->accepted_at)->not->toBeNull();
});

it('lets a member of B accept an invitation of A without touching B', function () {
    $user = User::factory()->create(['email' => 'student@example.test']);
    Membership::factory()->for($this->orgB)->for($user)->teacher()->create();
    $invitation = Invitation::factory()->for($this->orgA)->create(['email' => 'student@example.test']);

    inOrganization($user, $this->orgB)->get($invitation->url())->assertOk();
    inOrganization($user, $this->orgB)->post(acceptUrl($invitation))
        ->assertSessionHas('current_organization_id', $this->orgA->id);

    expect($user->roleIn($this->orgA->id))->toBe(MemberRole::Student)
        ->and($user->roleIn($this->orgB->id))->toBe(MemberRole::Teacher);
});

it('refuses a reused link', function () {
    $invitation = Invitation::factory()->for($this->orgA)->create(['email' => 'a@example.test']);
    $user = User::factory()->create(['email' => 'a@example.test']);

    $this->actingAs($user)->post(acceptUrl($invitation))->assertRedirect(route('dashboard'));
    Membership::query()->where('user_id', $user->id)->delete();

    $this->actingAs($user)->get($invitation->url())->assertOk()->assertSee('déjà été utilisée');
    $this->actingAs($user)->post(acceptUrl($invitation))->assertSessionHasErrors('invitation');

    expect($user->roleIn($this->orgA->id))->toBeNull();
});

it('refuses an expired link', function () {
    $invitation = Invitation::factory()->for($this->orgA)->create(['email' => 'a@example.test']);
    $user = User::factory()->create(['email' => 'a@example.test']);

    $this->travel(Invitation::VALID_FOR_DAYS + 1)->days();

    $this->actingAs($user)->get($invitation->url())->assertOk()->assertSee('a expiré');
    $this->actingAs($user)->post(acceptUrl($invitation))->assertSessionHasErrors('invitation');

    expect($user->roleIn($this->orgA->id))->toBeNull();
});

it('refuses a user signed in with another email', function () {
    $invitation = Invitation::factory()->for($this->orgA)->create(['email' => 'invited@example.test']);
    $other = User::factory()->create(['email' => 'other@example.test']);

    $this->actingAs($other)->get($invitation->url())->assertOk()->assertSee('destinée à invited@example.test');
    $this->actingAs($other)->post(acceptUrl($invitation))->assertSessionHasErrors('invitation');

    expect($other->roleIn($this->orgA->id))->toBeNull()
        ->and($invitation->fresh()->accepted_at)->toBeNull();
});

it('refuses a link whose signature or id was changed', function () {
    $invitation = Invitation::factory()->for($this->orgA)->create(['email' => 'a@example.test']);
    $forB = Invitation::factory()->for($this->orgB)->create(['email' => 'a@example.test']);
    $user = User::factory()->create(['email' => 'a@example.test']);

    $this->actingAs($user)->get(route('invitations.show', $invitation->id))->assertForbidden();
    $this->actingAs($user)->post(route('invitations.accept', $invitation->id))->assertForbidden();
    // The signature of A's invitation does not open B's.
    $this->actingAs($user)
        ->post(str_replace($invitation->id, $forB->id, acceptUrl($invitation)))
        ->assertForbidden();

    expect($user->organizations()->count())->toBe(0);
});

it('brings a visitor back to the invitation after signing in', function () {
    $invitation = Invitation::factory()->for($this->orgA)->create(['email' => 'a@example.test']);
    User::factory()->create(['email' => 'a@example.test', 'password' => 'Password4242']);

    $this->get($invitation->url())->assertRedirect(route('login'));

    $this->post(route('login'), ['email' => 'a@example.test', 'password' => 'Password4242'])
        ->assertRedirect($invitation->url());
});

it('requires email verification before accepting an invitation after registration', function () {
    Notification::fake();

    $invitation = Invitation::factory()->for($this->orgA)->create([
        'email' => 'new@example.test',
    ]);

    $this->get($invitation->url())->assertRedirect(route('login'));

    $this->post(route('register'), [
        'name' => 'Nouvelle',
        'email' => 'new@example.test',
        'password' => 'Password4242!',
        'password_confirmation' => 'Password4242!',
        'terms' => '1',
    ])->assertRedirect($invitation->url());

    $user = User::query()->where('email', 'new@example.test')->sole();

    expect($user->hasVerifiedEmail())->toBeFalse();

    $this->post(acceptUrl($invitation))
        ->assertRedirect(route('verification.notice'));

    expect($user->fresh()->roleIn($this->orgA->id))->toBeNull()
        ->and($invitation->fresh()->accepted_at)->toBeNull();

    $verificationUrl = URL::temporarySignedRoute(
        'verification.verify',
        now()->addMinutes(60),
        [
            'id' => $user->getKey(),
            'hash' => sha1($user->getEmailForVerification()),
        ],
    );

    $this->get($verificationUrl)->assertRedirect();

    expect($user->fresh()->hasVerifiedEmail())->toBeTrue();

    $this->post(acceptUrl($invitation))
        ->assertRedirect(route('dashboard'));

    expect($user->fresh()->roleIn($this->orgA->id))->toBe(MemberRole::Student)
        ->and($invitation->fresh()->accepted_at)->not->toBeNull();
});

it('shows the members link to admins only and the create link to everyone', function () {
    $student = User::factory()->create();
    Membership::factory()->for($this->orgA)->for($student)->create();

    inOrganization($this->admin, $this->orgA)->get(route('profile'))
        ->assertSee(route('organization.members'))
        ->assertSee(route('organizations.create'));

    inOrganization($student, $this->orgA)->get(route('profile'))
        ->assertDontSee(route('organization.members'))
        ->assertSee(route('organizations.create'));
});

it('renders the invitation email with the signed link', function () {
    $invitation = Invitation::factory()->for($this->orgA)->create([
        'email' => 'prof@example.test',
        'role' => MemberRole::Teacher,
        'invited_by' => $this->admin->id,
    ]);

    $html = (string) (new OrganizationInvitation($invitation))
        ->toMail(Notification::route('mail', $invitation->email))
        ->render();

    expect($html)->toContain('Académie A')
        ->toContain($this->admin->name)
        ->toContain('enseignant')
        ->toContain(e($invitation->url()));
});
