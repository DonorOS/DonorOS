<?php

declare(strict_types=1);

namespace App\Filament\Concerns;

use App\Enums\Ability;
use App\Models\User;
use Filament\Facades\Filament;

/**
 * Opens a page only to users whose role has one ability. Filament asks
 * `canAccess()` when the page is opened, on every request after that, and
 * when it builds the navigation, so the page is neither listed nor reachable
 * without it.
 */
trait RequiresAbility
{
    abstract protected static function ability(): Ability;

    public static function canAccess(): bool
    {
        return self::userAllows(static::ability());
    }

    protected static function userAllows(Ability $ability): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof User && $user->allows($ability);
    }
}
