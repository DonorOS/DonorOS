<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Filament\Pages\SignInSecurity;
use App\Models\User;
use App\Services\Auth\TwoStepSignIn;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Where the organization asks everyone to use two-step sign-in, takes a
 * person who has not set it up to the page where they do, whatever page
 * they asked for. Signing out stays open to them.
 *
 * The rule is read on each request, so it holds from the moment an admin
 * turns it on.
 */
final class RequireTwoStepSignIn
{
    /**
     * Routes open to a person who has yet to set it up.
     */
    private const array OPEN = ['filament.app.auth.logout'];

    public function __construct(
        private readonly TwoStepSignIn $twoStep,
    ) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user instanceof User || ! $this->twoStep->mustSetUp($user)) {
            return $next($request);
        }

        if ($request->routeIs(SignInSecurity::getRouteName(), ...self::OPEN)) {
            return $next($request);
        }

        return redirect()->guest(SignInSecurity::getUrl());
    }
}
