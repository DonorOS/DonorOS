<?php

declare(strict_types=1);

namespace App\Filament\Concerns;

use App\Filament\Pages\Extensions;
use App\Filament\Pages\Imports;
use App\Filament\Pages\Settings;
use App\Filament\Pages\TeamAndAccess;
use Filament\Navigation\NavigationItem;
use Filament\Pages\Enums\SubNavigationPosition;

use function Filament\Support\original_request;

/**
 * The tabs across the top of Settings: the organization, the team,
 * imports, and extensions. The sidebar keeps one Settings item for all of
 * them. An extension's settings page takes a slug under
 * `settings/extensions/` and uses this trait, which keeps Extensions
 * selected while it is open.
 *
 * The tab is chosen from the page that was opened, which stays the same
 * while the page updates itself.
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
                ->isActiveWhen(fn (): bool => original_request()->routeIs(Settings::getRouteName())),
            NavigationItem::make('Team & Access')
                ->url(TeamAndAccess::getUrl())
                ->visible(fn (): bool => TeamAndAccess::canAccess())
                ->isActiveWhen(fn (): bool => original_request()->routeIs(TeamAndAccess::getRouteName())),
            NavigationItem::make('Imports')
                ->url(Imports::getUrl())
                ->visible(fn (): bool => Imports::canAccess())
                ->isActiveWhen(fn (): bool => original_request()->routeIs(Imports::getRouteName().'*')),
            NavigationItem::make('Extensions')
                ->url(Extensions::getUrl())
                ->visible(fn (): bool => Extensions::canAccess())
                ->isActiveWhen(fn (): bool => original_request()->routeIs(Extensions::getRouteName().'*')),
        ];
    }

    public static function getSubNavigationPosition(): SubNavigationPosition
    {
        return SubNavigationPosition::Top;
    }
}
