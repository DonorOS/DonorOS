<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\User;
use Filament\Facades\Filament;
use Filament\Http\Middleware\Authenticate as FilamentAuthenticate;

/**
 * The workspace's sign-in check. A user who was deactivated while signed in
 * is signed out and sent to the sign-in page, as a visitor would be.
 */
final class Authenticate extends FilamentAuthenticate
{
    /**
     * @param  array<string>  $guards
     */
    protected function authenticate($request, array $guards): void
    {
        $guard = Filament::auth();
        $user = $guard->user();

        if ($user instanceof User && ! $user->isActive()) {
            $guard->logout();

            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        parent::authenticate($request, $guards);
    }
}
