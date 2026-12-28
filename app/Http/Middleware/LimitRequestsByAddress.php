<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Cache\RateLimiter;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Limits the requests one address may make in a minute, before anything
 * else is asked of the request.
 *
 * The framework's own throttle always runs after the sign-in check, so a
 * request that carries no token, or a bad one, is never counted by it. This
 * one keeps the place it is given in a route's middleware, ahead of that
 * check.
 */
final class LimitRequestsByAddress
{
    public function __construct(
        private readonly RateLimiter $limiter,
    ) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next, string $name, string $perMinute): Response
    {
        $key = "by-address:{$name}:".$request->ip();

        if ($this->limiter->tooManyAttempts($key, (int) $perMinute)) {
            return response('Too many requests.', Response::HTTP_TOO_MANY_REQUESTS, [
                'Retry-After' => (string) $this->limiter->availableIn($key),
            ]);
        }

        $this->limiter->hit($key, 60);

        return $next($request);
    }
}
