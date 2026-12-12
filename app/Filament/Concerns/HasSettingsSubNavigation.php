<?php

declare(strict_types=1);

namespace App\Filament\Concerns;

use App\Filament\Pages\Settings;
use App\Filament\Pages\TeamAndAccess;
use Filament\Navigation\NavigationItem;
use Filament\Pages\Enums\SubNavigationPosition;

/**
 * The tabs across the top of Settings: the organization and the team. The
 * sidebar keeps one Settings item for both.
 */
trait HasSettingsSubNavigation
{
    /**
     * @return array<NavigationItem>
     */
    public function getSubNavigation(): array
    {
        return [
            NavigationItem::make('Organization')
                ->url(Settings::getUrl())
                ->isActiveWhen(fn (): bool => request()->routeIs(Settings::getRouteName())),
            NavigationItem::make('Team & Access')
                ->url(TeamAndAccess::getUrl())
                ->visible(fn (): bool => TeamAndAccess::canAccess())
                ->isActiveWhen(fn (): bool => request()->routeIs(TeamAndAccess::getRouteName())),
        ];
    }

    public static function getSubNavigationPosition(): SubNavigationPosition
    {
        return SubNavigationPosition::Top;
    }
}
