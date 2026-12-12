<?php

declare(strict_types=1);

namespace App\Filament\Resources\GiftBatches;

use App\Filament\Resources\GiftBatches\Pages\EnterGiftBatch;
use App\Filament\Resources\GiftBatches\Pages\ListGiftBatches;
use App\Filament\Resources\GiftBatches\Tables\GiftBatchesTable;
use App\Models\GiftBatch;
use Filament\Resources\Resource;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * Batches of gifts keyed together, such as a day's mail. They live under
 * Gifts and have no item of their own in the sidebar.
 */
final class GiftBatchResource extends Resource
{
    protected static ?string $model = GiftBatch::class;

    protected static ?string $slug = 'gift-batches';

    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $modelLabel = 'batch';

    protected static ?string $pluralModelLabel = 'batches';

    public static function table(Table $table): Table
    {
        return GiftBatchesTable::configure($table);
    }

    /**
     * @return Builder<GiftBatch>
     */
    public static function getEloquentQuery(): Builder
    {
        return GiftBatch::query()->withCount('gifts')->withSum('gifts', 'amount_cents');
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function getPages(): array
    {
        return [
            'index' => ListGiftBatches::route('/'),
            'enter' => EnterGiftBatch::route('/{record}'),
        ];
    }
}
