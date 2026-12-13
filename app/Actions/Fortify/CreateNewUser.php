<?php

namespace App\Actions\Fortify;

use App\Models\User;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\CreatesNewUsers;

class CreateNewUser implements CreatesNewUsers
{
    use PasswordValidationRules;

    /**
     * "Email already taken" answers allowed per IP and per minute. Only that
     * error tells whether an account exists, so only it is counted: a class
     * registering from one IP is not slowed down by typos in the other fields.
     * Every attempt also counts towards the `register` limiter (ThrottleAuthForms).
     */
    private const TAKEN_EMAIL_ANSWERS_PER_MINUTE = 5;

    public function create(array $input): User
    {
        $key = 'register-taken-email:'.request()->ip();

        if (RateLimiter::tooManyAttempts($key, self::TAKEN_EMAIL_ANSWERS_PER_MINUTE)) {
            throw new ThrottleRequestsException(headers: ['Retry-After' => RateLimiter::availableIn($key)]);
        }

        if (is_string($input['email'] ?? null)) {
            $input['email'] = mb_strtolower(trim($input['email']));
        }

        $validator = Validator::make($input, [
            'name' => ['required', 'string', 'max:255'],
            'email' => [
                'required',
                'string',
                'email',
                'max:255',
                Rule::unique(User::class),
            ],
            'password' => $this->passwordRules(),
            'terms' => ['accepted'],
        ]);

        if ($validator->fails()) {
            if (isset($validator->failed()['email']['Unique'])) {
                RateLimiter::hit($key, 60);
            }

            throw new ValidationException($validator);
        }

        return User::create([
            'name' => $input['name'],
            'email' => $input['email'],
            'password' => $input['password'],
        ]);
    }
}
