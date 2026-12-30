<?php

declare(strict_types=1);

namespace App\Filament\Resources\Gifts\Tables;

use App\Enums\GiftStatus;
use App\Enums\LedgerStatus;
use App\Enums\PaymentMethod;
use App\Filament\Resources\Constituents\ConstituentResource;
use App\Filament\Resources\Gifts\GiftResource;
use App\Filament\Tables\MoneyColumn;
use App\Models\Gift;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Enums\PaginationMode;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * The gift ledger: one row for each entry, reversals included.
 */
final class GiftsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['donor', 'receipts', 'designations.fund', 'designations.campaign']))
            ->columns([
                TextColumn::make('gift_date')
                    ->label('Date')
                    ->date('M j, Y')
                    ->sortable(),
                TextColumn::make('donor.display_name')
                    ->label('Donor')
                    ->searchable()
                    ->weight('medium')
                    ->url(fn (Gift $record): string => ConstituentResource::getUrl('view', ['record' => $record->donor_id])),
                MoneyColumn::make('amount_cents')
                    ->label('Amount')
                    ->sortable(),
                MoneyColumn::make('tax_deductible_cents')
                    ->label('Deductible')
                    ->toggleable(),
                TextColumn::make('payment_method')
                    ->label('Method')
                    ->description(fn (Gift $record): ?string => $record->check_number === null ? null : "No. {$record->check_number}")
                    ->searchable(['check_number', 'processor_payment_id']),
                TextColumn::make('designations.fund.name')
                    ->label('Fund')
                    ->badge()
                    ->color('gray'),
                TextColumn::make('designations.campaign.name')
                    ->label('Campaign')
                    ->badge()
                    ->color('info')
                    ->placeholder('—')
                    ->toggleable(),
                TextColumn::make('ledger_status')
                    ->label('Status')
                    ->state(fn (Gift $record): LedgerStatus => $record->ledgerStatus())
                    ->badge(),
                TextColumn::make('acknowledgment')
                    ->label('Acknowledged')
                    ->state(fn (Gift $record): ?string => self::acknowledgment($record))
                    ->badge(fn (Gift $record): bool => $record->receiptInForce() === null)
                    ->color('warning')
                    ->fontFamily(fn (Gift $record): ?string => $record->receiptInForce() === null ? null : 'mono')
                    ->placeholder('—'),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->options(GiftStatus::class),
                SelectFilter::make('acknowledgment')
                    ->options([
                        'unacknowledged' => 'Unacknowledged',
                        'acknowledged' => 'Acknowledged',
                    ])
                    ->query(fn (Builder $query, array $data): Builder => match ($data['value'] ?? null) {
                        'unacknowledged' => $query->whereIn('gifts.id', Gift::query()->unacknowledged()->select('gifts.id')),
                        'acknowledged' => $query->whereIn('gifts.id', Gift::query()->acknowledged()->select('gifts.id')),
                        default => $query,
                    }),
                SelectFilter::make('payment_method')
                    ->label('Payment method')
                    ->options(PaymentMethod::class),
            ])
            ->defaultSort(fn (Builder $query): Builder => $query->orderByDesc('gift_date')->orderByDesc('gifts.id'))
            ->paginated([25, 50, 100])
            ->paginationMode(fn (HasTable $livewire): PaginationMode => self::paginationMode($livewire))
            ->recordUrl(fn (Gift $record): string => GiftResource::getUrl('view', ['record' => $record]))
            ->emptyStateHeading('No gifts yet')
            ->emptyStateDescription('Record the first one with Quick Gift.');
    }

    /**
     * The ledger is counted for its pager, but not while it is filtered to
     * the gifts acknowledged or still waiting. Which those are is found
     * from the receipts, so counting them reads the whole ledger, and the
     * page of rows would wait for it.
     */
    private static function paginationMode(HasTable $livewire): PaginationMode
    {
        return filled($livewire->getTableFilterState('acknowledgment')['value'] ?? null)
            ? PaginationMode::Simple
            : PaginationMode::Default;
    }

    /**
     * The receipt number of an acknowledged gift, or a flag on a standing
     * gift that has none. Drafts, reversals, and reversed gifts have neither.
     */
    private static function acknowledgment(Gift $gift): ?string
    {
        $receipt = $gift->receiptInForce();

        if ($receipt !== null) {
            return "#{$receipt->receipt_number}";
        }

        return in_array($gift->ledgerStatus(), [LedgerStatus::Posted, LedgerStatus::PartlyReversed], true)
            ? 'Unacknowledged'
            : null;
    }
}
