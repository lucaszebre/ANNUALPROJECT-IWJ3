<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Symfony\Component\HttpFoundation\Response;

/**
 * Throttles the Fortify forms that have no limiter of their own (Fortify only
 * throttles login). Added to Fortify's route middleware in config/fortify.php;
 * the limiters are defined in FortifyServiceProvider.
 */
class ThrottleAuthForms
{
    /** Route name => named rate limiter. */
    private const LIMITERS = [
        'register.store' => 'register',
        'password.email' => 'password-reset-link',
    ];

    public function __construct(private ThrottleRequests $throttle) {}

    public function handle(Request $request, Closure $next): Response
    {
        $limiter = self::LIMITERS[$request->route()?->getName()] ?? null;

        return $limiter === null
            ? $next($request)
            : $this->throttle->handle($request, $next, $limiter);
    }
}
