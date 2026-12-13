<?php

use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Password;

/**
 * What AuthenticateSession keeps in a session that was opened with the given password hash.
 */
function sessionOpenedWith(string $passwordHash): array
{
    return ['password_hash_web' => Auth::guard('web')->hashPasswordForCookie($passwordHash)];
}

it('logs out the other sessions after a password change', function () {
    $user = User::factory()->create(['password' => 'OldPassword4242']);
    $otherSession = sessionOpenedWith($user->password);

    $this->actingAs($user)
        ->from(route('profile'))
        ->put(route('user-password.update'), [
            'current_password' => 'OldPassword4242',
            'password' => 'NewPassword4242',
            'password_confirmation' => 'NewPassword4242',
        ])
        ->assertRedirect(route('profile'));

    // The session that changed the password stays logged in.
    $this->get(route('profile'))->assertOk();
    $this->assertAuthenticatedAs($user);

    $this->actingAs($user->fresh())
        ->withSession($otherSession)
        ->get(route('profile'))
        ->assertRedirect(route('login'));
    $this->assertGuest();
});

it('logs out the other sessions after a password reset', function () {
    $user = User::factory()->create(['password' => 'OldPassword4242']);
    $otherSession = sessionOpenedWith($user->password);

    $this->post('/reset-password', [
        'token' => Password::broker()->createToken($user),
        'email' => $user->email,
        'password' => 'NewStrongPassword42',
        'password_confirmation' => 'NewStrongPassword42',
    ])->assertRedirect(route('login'));

    $this->actingAs($user->fresh())
        ->withSession($otherSession)
        ->get(route('profile'))
        ->assertRedirect(route('login'));
    $this->assertGuest();
});

it('keeps a session whose password did not change', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->withSession(sessionOpenedWith($user->password))
        ->get(route('profile'))
        ->assertOk();
    $this->assertAuthenticatedAs($user);
});
