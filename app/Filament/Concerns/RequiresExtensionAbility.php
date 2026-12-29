<?php

declare(strict_types=1);

namespace App\Filament\Concerns;

use App\Models\User;
use App\Services\Extensions\ExtensionAbilities;
use Filament\Facades\Filament;

/**
 * Opens a page of an extension only to users who hold one of the
 * abilities it declares, as `RequiresAbility` does with an ability of the
 * core. The page is neither listed nor reachable without it.
 */
trait RequiresExtensionAbility
{
    /**
     * The name of an ability the extension declares: `event_tickets.manage`.
     */
    abstract protected static function extensionAbility(): string;

    public static function canAccess(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof User && app(ExtensionAbilities::class)->allows($user, static::extensionAbility());
    }
}
