<?php

declare(strict_types=1);

namespace App\Filament\Pages\Reports;

use App\Enums\StewardshipCueType;
use App\Filament\Resources\Constituents\ConstituentResource;
use App\Filament\Tables\MoneyColumn;
use App\Models\RecurringPlan;
use App\Services\Money\MoneyService;
use App\Services\Views\OperationalViewService;
use BackedEnum;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Recurring gifts that are still being paid, by a card that has expired or
 * is about to. The donor can be asked for a new card before a charge fails.
 */
final class ExpiringCards extends OperationalView
{
    protected static ?string $title = 'Expiring Cards';

    protected static ?string $slug = 'reports/expiring-cards';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCreditCard;

    public static function description(): string
    {
        return 'Active recurring gifts whose card has expired or expires within '.StewardshipCueType::CARD_EXPIRY_DAYS.' days.';
    }

    public static function records(): Builder
    {
        return app(OperationalViewService::class)->plansWithExpiringCards();
    }

    public function table(Table $table): Table
    {
        return parent::table($table)
            ->defaultSort('payment_method_expires_on')
            ->recordUrl(fn (RecurringPlan $record): ?string => ConstituentResource::profileUrl($record->constituent_id));
    }

    protected function columns(): array
    {
        return [
            TextColumn::make('constituent.display_name')
                ->label('Donor')
                ->weight('medium')
                ->searchable(),
            MoneyColumn::make('amount_cents')
                ->label('Amount')
                ->sortable(),
            TextColumn::make('frequency'),
            TextColumn::make('payment_method_expires_on')
                ->label('Card expires')
                ->date('M Y')
                ->sortable(),
            TextColumn::make('next_charge_on')
                ->label('Next charge')
                ->date('M j, Y')
                ->placeholder('—')
                ->sortable(),
            TextColumn::make('constituent.primaryEmail.email')
                ->label('Email')
                ->placeholder('—'),
        ];
    }

    protected function exportColumns(): array
    {
        $money = app(MoneyService::class);

        return [
            'Donor' => fn (Model $plan): ?string => $plan->getRelationValue('constituent')?->getAttribute('display_name'),
            'Amount' => fn (Model $plan): string => $money->toDecimal((int) $plan->getAttribute('amount_cents')),
            'Currency' => fn (Model $plan): ?string => $plan->getAttribute('currency'),
            'Frequency' => fn (Model $plan): ?string => $plan->getAttribute('frequency')?->getLabel(),
            'Card expires' => fn (Model $plan): ?string => $plan->getAttribute('payment_method_expires_on')?->format('Y-m'),
            'Next charge' => fn (Model $plan): ?string => $plan->getAttribute('next_charge_on')?->toDateString(),
            'Email' => fn (Model $plan): ?string => $plan->getRelationValue('constituent')?->getRelationValue('primaryEmail')?->getAttribute('email'),
            'Phone' => fn (Model $plan): ?string => $plan->getRelationValue('constituent')?->getRelationValue('primaryPhone')?->getAttribute('number'),
        ];
    }
}
