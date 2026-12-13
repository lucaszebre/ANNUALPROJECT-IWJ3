<?php

namespace App\Providers;

use App\Actions\Fortify\CreateNewUser;
use App\Actions\Fortify\ResetUserPassword;
use App\Actions\Fortify\UpdateUserPassword;
use App\Actions\Fortify\UpdateUserProfileInformation;
use App\Http\Responses\GenericPasswordResetLinkResponse;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Laravel\Fortify\Contracts\FailedPasswordResetLinkRequestResponse;
use Laravel\Fortify\Contracts\SuccessfulPasswordResetLinkRequestResponse;
use Laravel\Fortify\Fortify;

class FortifyServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Aucun binding supplémentaire.
    }

    public function boot(): void
    {
        $this->app->singleton(
            FailedPasswordResetLinkRequestResponse::class,
            GenericPasswordResetLinkResponse::class
        );
        $this->app->singleton(
            SuccessfulPasswordResetLinkRequestResponse::class,
            GenericPasswordResetLinkResponse::class
        );

        Fortify::createUsersUsing(CreateNewUser::class);
        Fortify::resetUserPasswordsUsing(ResetUserPassword::class);
        Fortify::updateUserProfileInformationUsing(UpdateUserProfileInformation::class);
        Fortify::updateUserPasswordsUsing(UpdateUserPassword::class);

        Fortify::loginView(fn () => view('auth.login'));
        Fortify::registerView(fn () => view('auth.register'));

        Fortify::verifyEmailView(
            fn () => view('auth.verify-email')
        );

        Fortify::requestPasswordResetLinkView(
            fn () => view('auth.forgot-password')
        );

        Fortify::resetPasswordView(
            fn (Request $request) => view('auth.reset-password', [
                'request' => $request,
            ])
        );

        RateLimiter::for('login', function (Request $request): Limit {
            $key = Str::transliterate(
                Str::lower((string) $request->input('email')).'|'.$request->ip()
            );

            return Limit::perMinute(5)->by($key);
        });

        // Every registration attempt, per IP, against bulk sign-ups. Loose, because a
        // class registering together shares one IP. Probing for existing accounts has
        // its own, tighter limit in CreateNewUser.
        RateLimiter::for('register', fn (Request $request): Limit => Limit::perMinute(30)->by($request->ip()));

        // The broker already sends at most one link per email every 60 s; this caps
        // how many addresses one IP can send reset emails to.
        RateLimiter::for('password-reset-link', fn (Request $request): Limit => Limit::perMinute(5)->by($request->ip()));
    }
}
