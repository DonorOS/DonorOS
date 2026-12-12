<?php

declare(strict_types=1);

namespace App\Filament\Tables;

use App\Services\Money\MoneyService;
use Filament\Support\Enums\Alignment;
use Filament\Tables\Columns\TextColumn;
use Illuminate\Database\Eloquent\Model;

/**
 * A column of amounts held in cents: right-aligned, in tabular numerals,
 * formatted by `MoneyService` in the currency of the record or of the gift
 * it belongs to.
 */
final class MoneyColumn extends TextColumn
{
    protected function setUp(): void
    {
        parent::setUp();

        $this
            ->alignment(Alignment::End)
            ->extraAttributes(['class' => 'tabular-nums'])
            ->formatStateUsing(fn (mixed $state, ?Model $record): ?string => is_numeric($state)
                ? app(MoneyService::class)->format(
                    (int) $state,
                    (string) (data_get($record, 'currency') ?? data_get($record, 'gift.currency') ?? 'USD'),
                )
                : null);
    }
}
