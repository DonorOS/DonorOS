<?php

declare(strict_types=1);

namespace App\Filament\Pages\Reports;

use App\Filament\Resources\Constituents\ConstituentResource;
use App\Filament\Tables\MoneyColumn;
use App\Models\Constituent;
use App\Services\Money\MoneyService;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * A view that lists donors with their giving in the period the view is
 * about, their lifetime giving, and their last gift.
 */
abstract class DonorView extends OperationalView
{
    /**
     * The heading of the column that holds the period's giving.
     */
    abstract protected function periodLabel(): string;

    public function table(Table $table): Table
    {
        return parent::table($table)
            ->defaultSort('period_cents', 'desc')
            ->recordUrl(fn (Constituent $record): string => ConstituentResource::getUrl('view', ['record' => $record]));
    }

    protected function columns(): array
    {
        return [
            TextColumn::make('display_name')
                ->label('Donor')
                ->weight('medium')
                ->searchable(query: fn (Builder $query, string $search): Builder => $query->whereIn('constituents.id', Constituent::query()->search($search)->select('constituents.id')))
                ->sortable(['sort_name']),
            TextColumn::make('primaryEmail.email')
                ->label('Email')
                ->placeholder('—'),
            TextColumn::make('primaryPhone.number')
                ->label('Phone')
                ->placeholder('—')
                ->toggleable(),
            MoneyColumn::make('period_cents')
                ->label($this->periodLabel())
                ->sortable(),
            MoneyColumn::make('lifetime_cents')
                ->label('Lifetime')
                ->sortable(),
            TextColumn::make('last_gift_on')
                ->label('Last gift')
                ->date('M j, Y')
                ->sortable(),
        ];
    }

    protected function exportColumns(): array
    {
        $money = app(MoneyService::class);

        return [
            'Donor' => fn (Model $donor): ?string => $donor->getAttribute('display_name'),
            'Type' => fn (Model $donor): ?string => $donor->getAttribute('type')?->getLabel(),
            'Email' => fn (Model $donor): ?string => $donor->getRelationValue('primaryEmail')?->getAttribute('email'),
            'Phone' => fn (Model $donor): ?string => $donor->getRelationValue('primaryPhone')?->getAttribute('number'),
            $this->periodLabel() => fn (Model $donor): string => $money->toDecimal((int) $donor->getAttribute('period_cents')),
            'Lifetime' => fn (Model $donor): string => $money->toDecimal((int) $donor->getAttribute('lifetime_cents')),
            'Last gift' => fn (Model $donor): ?string => filled($donor->getAttribute('last_gift_on')) ? substr((string) $donor->getAttribute('last_gift_on'), 0, 10) : null,
        ];
    }
}
