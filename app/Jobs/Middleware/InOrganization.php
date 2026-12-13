<?php

namespace App\Jobs\Middleware;

use App\Support\CurrentOrganization;
use Closure;

/**
 * Runs a queued job in the organisation of the data it works on, so its queries are limited
 * to that organisation and it cannot create rows in another one, like a web request.
 */
final readonly class InOrganization
{
    public function __construct(private string $organizationId) {}

    public function handle(object $job, Closure $next): mixed
    {
        return app(CurrentOrganization::class)->within($this->organizationId, fn () => $next($job));
    }
}
