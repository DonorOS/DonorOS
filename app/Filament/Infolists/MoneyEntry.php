<?php

declare(strict_types=1);

namespace App\Filament\Infolists;

use App\Services\Money\MoneyService;
use Filament\Infolists\Components\TextEntry;
use Illuminate\Database\Eloquent\Model;

/**
 * An amount held in cents, in tabular numerals, formatted by `MoneyService`
 * in the currency of the record or of the gift it belongs to.
 */
final class MoneyEntry extends TextEntry
{
    protected function setUp(): void
    {
        parent::setUp();

        $this
            ->extraAttributes(['class' => 'tabular-nums'])
            ->formatStateUsing(fn (mixed $state, ?Model $record): ?string => is_numeric($state)
                ? app(MoneyService::class)->format(
                    (int) $state,
                    (string) (data_get($record, 'currency') ?? data_get($record, 'gift.currency') ?? 'USD'),
                )
                : null);
    }
}
