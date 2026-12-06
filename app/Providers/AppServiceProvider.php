<?php

namespace App\Providers;

use App\Enums\MemberRole;
use App\Models\Comment;
use App\Models\Course;
use App\Models\Lesson;
use App\Models\User;
use App\Policies\CommentPolicy;
use App\Policies\CoursePolicy;
use App\Policies\LessonPolicy;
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
        $this->app->scoped(CurrentOrganization::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Gate::policy(Course::class, CoursePolicy::class);
        Gate::policy(Lesson::class, LessonPolicy::class);
        Gate::policy(Comment::class, CommentPolicy::class);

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
