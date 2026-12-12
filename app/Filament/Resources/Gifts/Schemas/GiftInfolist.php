<?php

declare(strict_types=1);

namespace App\Filament\Resources\Gifts\Schemas;

use App\Enums\LedgerStatus;
use App\Filament\Infolists\MoneyEntry;
use App\Filament\Resources\Constituents\ConstituentResource;
use App\Filament\Resources\Gifts\GiftResource;
use App\Models\Gift;
use App\Models\SoftCredit;
use App\Services\Receipts\ReceiptHistoryService;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\RepeatableEntry\TableColumn;
use Filament\Infolists\Components\TextEntry;
use Filament\Infolists\Components\ViewEntry;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontFamily;
use Filament\Support\Enums\TextSize;
use Illuminate\Database\Eloquent\Collection;

/**
 * The detail view of one ledger entry.
 */
final class GiftInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->columns(3)
            ->components([
                Group::make([
                    self::entry(),
                    self::designations(),
                    self::softCredits(),
                    self::tribute(),
                ])->columnSpan(2),
                Group::make([
                    self::ledger(),
                    self::receipts(),
                    self::memo(),
                ])->columnSpan(1),
            ]);
    }

    private static function entry(): Section
    {
        return Section::make('Gift')
            ->columns(3)
            ->schema([
                MoneyEntry::make('amount_cents')
                    ->label('Amount')
                    ->size(TextSize::Large)
                    ->weight('bold'),
                MoneyEntry::make('tax_deductible_cents')
                    ->label('Tax-deductible'),
                MoneyEntry::make('fair_market_value_cents')
                    ->label('Benefits received'),
                TextEntry::make('donor.display_name')
                    ->label('Donor')
                    ->url(fn (Gift $record): string => ConstituentResource::getUrl('view', ['record' => $record->donor_id]))
                    ->color('primary'),
                TextEntry::make('gift_date')
                    ->label('Gift date')
                    ->date('F j, Y'),
                TextEntry::make('payment_method')
                    ->label('Payment method'),
                TextEntry::make('check_number')
                    ->label('Check number')
                    ->fontFamily(FontFamily::Mono)
                    ->visible(fn (Gift $record): bool => $record->check_number !== null),
                TextEntry::make('processor_payment_id')
                    ->label('Gateway payment')
                    ->fontFamily(FontFamily::Mono)
                    ->visible(fn (Gift $record): bool => $record->processor_payment_id !== null),
                TextEntry::make('is_anonymous')
                    ->label('Recognition')
                    ->state(fn (Gift $record): string => $record->is_anonymous ? 'Anonymous' : 'Named'),
            ]);
    }

    private static function designations(): Section
    {
        return Section::make('Designations')
            ->schema([
                RepeatableEntry::make('designations')
                    ->hiddenLabel()
                    ->table([
                        TableColumn::make('Fund'),
                        TableColumn::make('Campaign'),
                        TableColumn::make('Amount'),
                    ])
                    ->schema([
                        TextEntry::make('fund.name')->label('Fund'),
                        TextEntry::make('campaign.name')->label('Campaign')->placeholder('—'),
                        MoneyEntry::make('amount_cents')->label('Amount'),
                    ]),
            ]);
    }

    private static function softCredits(): Section
    {
        return Section::make('Soft credits')
            ->description('Recognition only. Soft credits are not revenue and are never receipted.')
            ->visible(fn (Gift $record): bool => $record->softCredits->isNotEmpty())
            ->schema([
                RepeatableEntry::make('softCredits')
                    ->hiddenLabel()
                    ->table([
                        TableColumn::make('Credited to'),
                        TableColumn::make('Role'),
                        TableColumn::make('Amount'),
                    ])
                    ->schema([
                        TextEntry::make('constituent.display_name')
                            ->label('Credited to')
                            ->url(fn (SoftCredit $record): string => ConstituentResource::getUrl('view', ['record' => $record->constituent_id]))
                            ->color('primary'),
                        TextEntry::make('type')->label('Role'),
                        MoneyEntry::make('amount_cents')->label('Amount'),
                    ]),
            ]);
    }

    private static function tribute(): Section
    {
        return Section::make('Tribute')
            ->columns(2)
            ->visible(fn (Gift $record): bool => $record->tribute !== null)
            ->schema([
                TextEntry::make('tribute.type')
                    ->label('Type'),
                TextEntry::make('tribute.honoree_name')
                    ->label('Honoree'),
                TextEntry::make('tribute.notifyee_name')
                    ->label('Notify')
                    ->placeholder('—'),
                TextEntry::make('tribute.notifyee_email')
                    ->label('Notify by email')
                    ->placeholder('—'),
            ]);
    }

    private static function ledger(): Section
    {
        return Section::make('Ledger')
            ->schema([
                TextEntry::make('ledger_status')
                    ->label('Status')
                    ->state(fn (Gift $record): LedgerStatus => $record->ledgerStatus())
                    ->badge(),
                Grid::make(2)->schema([
                    TextEntry::make('id')
                        ->label('Entry')
                        ->prefix('#')
                        ->fontFamily(FontFamily::Mono),
                    TextEntry::make('posted_at')
                        ->label('Posted')
                        ->dateTime('M j, Y g:i A')
                        ->placeholder('Not posted'),
                ]),
                MoneyEntry::make('standing')
                    ->label('Standing after reversals')
                    ->state(fn (Gift $record): int => $record->standingCents())
                    ->visible(fn (Gift $record): bool => $record->ledgerStatus() === LedgerStatus::PartlyReversed),
                TextEntry::make('receipt')
                    ->label('Receipt')
                    ->state(fn (Gift $record): ?string => ($receipt = $record->receiptInForce()) === null ? null : "#{$receipt->receipt_number}")
                    ->fontFamily(fn (Gift $record): FontFamily => $record->receiptInForce() === null ? FontFamily::Sans : FontFamily::Mono)
                    ->placeholder(fn (Gift $record): string => $record->acknowledged_elsewhere ? 'Acknowledged before it was imported' : 'Not acknowledged')
                    ->visible(fn (Gift $record): bool => $record->receiptInForce() !== null
                        || in_array($record->ledgerStatus(), [LedgerStatus::Posted, LedgerStatus::PartlyReversed], true)),
                TextEntry::make('batch.name')
                    ->label('Batch')
                    ->visible(fn (Gift $record): bool => $record->batch_id !== null),
                TextEntry::make('reverses_gift_id')
                    ->label('Reverses')
                    ->prefix('Entry #')
                    ->fontFamily(FontFamily::Mono)
                    ->url(fn (Gift $record): ?string => $record->reverses_gift_id === null ? null : GiftResource::getUrl('view', ['record' => $record->reverses_gift_id]))
                    ->color('primary')
                    ->visible(fn (Gift $record): bool => $record->reverses_gift_id !== null),
                TextEntry::make('reversal_reason')
                    ->label('Reason')
                    ->visible(fn (Gift $record): bool => $record->reversal_reason !== null),
                TextEntry::make('replaces_gift_id')
                    ->label('Corrects')
                    ->prefix('Entry #')
                    ->fontFamily(FontFamily::Mono)
                    ->url(fn (Gift $record): ?string => $record->replaces_gift_id === null ? null : GiftResource::getUrl('view', ['record' => $record->replaces_gift_id]))
                    ->color('primary')
                    ->visible(fn (Gift $record): bool => $record->replaces_gift_id !== null),
                TextEntry::make('replacement.id')
                    ->label('Corrected by')
                    ->prefix('Entry #')
                    ->fontFamily(FontFamily::Mono)
                    ->url(fn (Gift $record): ?string => $record->replacement === null ? null : GiftResource::getUrl('view', ['record' => $record->replacement]))
                    ->color('primary')
                    ->visible(fn (Gift $record): bool => $record->replacement !== null),
                RepeatableEntry::make('reversals')
                    ->label('Reversals')
                    ->visible(fn (Gift $record): bool => $record->reversals->isNotEmpty())
                    ->table([
                        TableColumn::make('Date'),
                        TableColumn::make('Amount'),
                    ])
                    ->schema([
                        TextEntry::make('gift_date')
                            ->label('Date')
                            ->date('M j, Y')
                            ->url(fn (Gift $record): string => GiftResource::getUrl('view', ['record' => $record]))
                            ->color('primary'),
                        MoneyEntry::make('amount_cents')->label('Amount'),
                    ]),
            ]);
    }

    /**
     * Every receipt that has listed the gift, voided ones included.
     */
    private static function receipts(): Section
    {
        return Section::make('Receipts')
            ->visible(fn (Gift $record): bool => $record->receipts->isNotEmpty())
            ->schema([
                ViewEntry::make('receipt_history')
                    ->hiddenLabel()
                    ->view('filament.app.receipts.history')
                    ->state(fn (Gift $record): Collection => app(ReceiptHistoryService::class)->forGift($record)),
            ]);
    }

    private static function memo(): Section
    {
        return Section::make('Memo')
            ->visible(fn (Gift $record): bool => filled($record->memo))
            ->schema([
                TextEntry::make('memo')
                    ->hiddenLabel(),
            ]);
    }
}
