<?php

declare(strict_types=1);

namespace App\Filament\Resources\Gifts;

use App\Filament\Pages\Receipts;
use App\Filament\Resources\GiftBatches\GiftBatchResource;
use App\Filament\Resources\Gifts\Pages\ListGifts;
use App\Filament\Resources\Gifts\Pages\ViewGift;
use App\Filament\Resources\Gifts\Schemas\GiftInfolist;
use App\Filament\Resources\Gifts\Tables\GiftsTable;
use App\Models\Gift;
use App\Services\Money\MoneyService;
use App\Services\Search\WorkspaceSearchService;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * The gift ledger. Gifts are entered through Quick Gift and corrected
 * through the reverse and adjust actions, so the resource has no create or
 * edit page.
 */
final class GiftResource extends Resource
{
    protected static ?string $model = Gift::class;

    protected static ?string $slug = 'gifts';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedGift;

    protected static ?int $navigationSort = 3;

    protected static ?int $globalSearchSort = 3;

    public static function table(Table $table): Table
    {
        return GiftsTable::configure($table);
    }

    public static function infolist(Schema $schema): Schema
    {
        return GiftInfolist::configure($schema);
    }

    /**
     * @return Builder<Gift>
     */
    public static function getEloquentQuery(): Builder
    {
        return Gift::query()->withReversedCents();
    }

    public static function canCreate(): bool
    {
        return false;
    }

    /**
     * Batches and receipts are part of Gifts, so their pages keep the
     * sidebar item lit.
     *
     * @return list<string>
     */
    public static function getNavigationItemActiveRoutePattern(): array
    {
        return [
            self::getRouteBaseName().'.*',
            GiftBatchResource::getRouteBaseName().'.*',
            Receipts::getRouteName(),
        ];
    }

    /**
     * The address of a gift, for someone who may open it.
     */
    public static function giftUrl(Gift|int $gift): ?string
    {
        return self::canAccess() ? self::getUrl('view', ['record' => $gift]) : null;
    }

    public static function getPages(): array
    {
        return [
            'index' => ListGifts::route('/'),
            'view' => ViewGift::route('/{record}'),
        ];
    }

    /**
     * A gift is found by its donor, its check number, the gateway's payment
     * id, its receipt number, or an id from another system.
     *
     * @return list<string>
     */
    public static function getGloballySearchableAttributes(): array
    {
        return [
            'donor.display_name',
            'check_number',
            'processor_payment_id',
            'receipts.receipt_number',
            'externalReferences.external_id',
        ];
    }

    /**
     * Each word must name the gift through one of the attributes above. The
     * gifts it names are found through an index for each, before the ledger
     * is read: see WorkspaceSearchService.
     *
     * @param  Builder<Gift>  $query
     */
    protected static function applyGlobalSearchAttributeConstraints(Builder $query, string $search): void
    {
        app(WorkspaceSearchService::class)->gifts($query, $search);
    }

    /**
     * @return Builder<Gift>
     */
    public static function getGlobalSearchEloquentQuery(): Builder
    {
        return self::getEloquentQuery()
            ->with(['donor', 'receipts'])
            ->orderByDesc('gift_date')
            ->orderByDesc('id');
    }

    public static function getGlobalSearchResultTitle(Model $record): string
    {
        if (! $record instanceof Gift) {
            return '';
        }

        return app(MoneyService::class)->format($record->amount_cents, $record->currency).' from '.$record->donor->display_name;
    }

    /**
     * @return array<string, string>
     */
    public static function getGlobalSearchResultDetails(Model $record): array
    {
        if (! $record instanceof Gift) {
            return [];
        }

        $receipt = $record->receiptInForce();

        return array_filter([
            'Date' => $record->gift_date->format('M j, Y'),
            'Status' => $record->ledgerStatus()->getLabel(),
            'Check' => $record->check_number,
            'Receipt' => $receipt === null ? null : "#{$receipt->receipt_number}",
        ]);
    }
}
