<?php

declare(strict_types=1);

namespace App\Filament\Concerns;

use App\Filament\Pages\Receipts;
use App\Filament\Resources\GiftBatches\GiftBatchResource;
use App\Filament\Resources\Gifts\GiftResource;
use Filament\Navigation\NavigationItem;
use Filament\Pages\Enums\SubNavigationPosition;

use function Filament\Support\original_request;

/**
 * The tabs across the top of the Gifts destination: the ledger, batch entry,
 * and receipts. The sidebar keeps one Gifts item for all three.
 */
trait HasGiftsSubNavigation
{
    /**
     * @return array<NavigationItem>
     */
    public function getSubNavigation(): array
    {
        return [
            NavigationItem::make('Ledger')
                ->url(GiftResource::getUrl())
                ->isActiveWhen(fn (): bool => original_request()->routeIs(GiftResource::getRouteBaseName().'.*')),
            NavigationItem::make('Batches')
                ->url(GiftBatchResource::getUrl())
                ->isActiveWhen(fn (): bool => original_request()->routeIs(GiftBatchResource::getRouteBaseName().'.*')),
            NavigationItem::make('Receipts')
                ->url(Receipts::getUrl())
                ->isActiveWhen(fn (): bool => original_request()->routeIs(Receipts::getRouteName())),
        ];
    }

    public static function getSubNavigationPosition(): SubNavigationPosition
    {
        return SubNavigationPosition::Top;
    }
}
