<?php

declare(strict_types=1);

namespace App\Filament\Pages\Reports;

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

final class RecurringAttention extends OperationalView
{
    protected static ?string $title = 'Failed & Past-Due Recurring';

    protected static ?string $slug = 'reports/recurring-attention';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowPath;

    public static function description(): string
    {
        return 'Recurring gifts whose last charge failed.';
    }

    public static function records(): Builder
    {
        return app(OperationalViewService::class)->troubledRecurringPlans();
    }

    public function table(Table $table): Table
    {
        return parent::table($table)
            ->defaultSort('last_failed_at', 'desc')
            ->recordUrl(fn (RecurringPlan $record): string => ConstituentResource::getUrl('view', ['record' => $record->constituent_id]));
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
            TextColumn::make('status')
                ->badge(),
            TextColumn::make('last_failure_reason')
                ->label('Reason')
                ->formatStateUsing(fn (string $state): string => ucfirst(str_replace('_', ' ', $state)))
                ->placeholder('—'),
            TextColumn::make('failure_count')
                ->label('Attempts')
                ->numeric()
                ->sortable(),
            TextColumn::make('last_failed_at')
                ->label('Last failed')
                ->date('M j, Y')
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
            'Status' => fn (Model $plan): ?string => $plan->getAttribute('status')?->getLabel(),
            'Reason' => fn (Model $plan): ?string => $plan->getAttribute('last_failure_reason'),
            'Attempts' => fn (Model $plan): int => (int) $plan->getAttribute('failure_count'),
            'Last failed' => fn (Model $plan): ?string => $plan->getAttribute('last_failed_at')?->toDateString(),
            'Email' => fn (Model $plan): ?string => $plan->getRelationValue('constituent')?->getRelationValue('primaryEmail')?->getAttribute('email'),
            'Phone' => fn (Model $plan): ?string => $plan->getRelationValue('constituent')?->getRelationValue('primaryPhone')?->getAttribute('number'),
        ];
    }
}
