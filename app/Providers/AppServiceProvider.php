<?php

namespace App\Providers;

use App\Enums\MemberRole;
use App\Models\User;
use App\Support\CurrentOrganization;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // One per request or queued job (see CurrentOrganization).
        $this->app->scoped(CurrentOrganization::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Role checks used by the navigation (@can), scoped to the selected organisation.
        Gate::define('teach', function (User $user): bool {
            $organizationId = app(CurrentOrganization::class)->id();

            return $organizationId !== null
                && in_array($user->roleIn($organizationId), [MemberRole::Teacher, MemberRole::Admin], true);
        });

        Gate::define('administer', function (User $user): bool {
            $organizationId = app(CurrentOrganization::class)->id();

            return $organizationId !== null
                && $user->roleIn($organizationId) === MemberRole::Admin;
        });
    }
}
