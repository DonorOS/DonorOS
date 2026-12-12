<?php

declare(strict_types=1);

namespace App\Filament\Concerns;

use App\Filament\Pages\Imports;
use App\Filament\Pages\Settings;
use App\Filament\Pages\TeamAndAccess;
use Filament\Navigation\NavigationItem;
use Filament\Pages\Enums\SubNavigationPosition;

/**
 * The tabs across the top of Settings: the organization, the team, and
 * imports. The sidebar keeps one Settings item for all three.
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
            NavigationItem::make('Imports')
                ->url(Imports::getUrl())
                ->visible(fn (): bool => Imports::canAccess())
                ->isActiveWhen(fn (): bool => request()->routeIs(Imports::getRouteName().'*')),
        ];
    }

    public static function getSubNavigationPosition(): SubNavigationPosition
    {
        return SubNavigationPosition::Top;
    }
}
