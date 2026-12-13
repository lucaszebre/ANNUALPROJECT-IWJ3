<?php

use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    Cache::flush();
});

function throttledRegistration(int $n): array
{
    return [
        'name' => "Student {$n}",
        'email' => "student{$n}@example.test",
        'password' => 'StrongPassword42',
        'password_confirmation' => 'StrongPassword42',
        'terms' => '1',
    ];
}

it('lets a whole class register from one IP, then stops bulk sign-ups', function () {
    foreach (range(1, 30) as $n) {
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])
            ->post('/register', throttledRegistration($n))
            ->assertRedirect('/post-login');
        auth()->logout();
    }

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])
        ->post('/register', throttledRegistration(31))
        ->assertStatus(429);

    expect(User::where('email', 'student31@example.test')->exists())->toBeFalse();
});

it('rate limits "email already taken" answers, so accounts cannot be probed', function () {
    User::factory()->create(['email' => 'taken@example.test']);

    foreach (range(1, 5) as $_) {
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.8'])
            ->post('/register', ['email' => 'taken@example.test'])
            ->assertSessionHasErrors('email');
    }

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.8'])
        ->post('/register', throttledRegistration(1))
        ->assertStatus(429);
});

it('does not count other validation errors towards the taken-email limit', function () {
    foreach (range(1, 10) as $_) {
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])
            ->post('/register', [...throttledRegistration(1), 'password_confirmation' => 'typo'])
            ->assertSessionHasErrors('password');
    }

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])
        ->post('/register', throttledRegistration(1))
        ->assertRedirect('/post-login');
});

it('does not let one IP use up the limits of another', function () {
    User::factory()->create(['email' => 'taken@example.test']);

    foreach (range(1, 31) as $_) {
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.10'])
            ->post('/register', ['email' => 'taken@example.test']);
    }

    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.1'])
        ->post('/register', throttledRegistration(1))
        ->assertRedirect('/post-login');
});

it('rate limits password reset link requests from the same IP', function () {
    Notification::fake();

    foreach (range(1, 5) as $n) {
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.11'])
            ->post('/forgot-password', ['email' => "someone{$n}@example.test"])
            ->assertSessionHas('status');
    }

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.11'])
        ->post('/forgot-password', ['email' => 'someone6@example.test'])
        ->assertStatus(429);
});

it('does not throttle the register page itself', function () {
    foreach (range(1, 35) as $_) {
        $this->get('/register')->assertOk();
    }
});
