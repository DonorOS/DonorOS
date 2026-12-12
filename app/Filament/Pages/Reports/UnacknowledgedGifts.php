<?php

declare(strict_types=1);

namespace App\Filament\Pages\Reports;

use App\Filament\Resources\Gifts\GiftResource;
use App\Filament\Tables\MoneyColumn;
use App\Models\Gift;
use App\Services\Money\MoneyService;
use App\Services\Views\OperationalViewService;
use BackedEnum;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

final class UnacknowledgedGifts extends OperationalView
{
    protected static ?string $title = 'Unacknowledged Gifts';

    protected static ?string $slug = 'reports/unacknowledged-gifts';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedEnvelope;

    public static function description(): string
    {
        return 'Posted gifts that no receipt acknowledges yet.';
    }

    public static function records(): Builder
    {
        return app(OperationalViewService::class)->unacknowledgedGifts();
    }

    public function table(Table $table): Table
    {
        return parent::table($table)
            ->defaultSort(fn (Builder $query): Builder => $query->orderBy('gift_date')->orderBy('gifts.id'))
            ->recordUrl(fn (Gift $record): string => GiftResource::getUrl('view', ['record' => $record]))
            ->emptyStateHeading('Every gift has been acknowledged');
    }

    protected function columns(): array
    {
        return [
            TextColumn::make('gift_date')
                ->label('Date')
                ->date('M j, Y')
                ->sortable(),
            TextColumn::make('donor.display_name')
                ->label('Donor')
                ->weight('medium')
                ->searchable(),
            MoneyColumn::make('amount_cents')
                ->label('Amount')
                ->sortable(),
            MoneyColumn::make('tax_deductible_cents')
                ->label('Deductible'),
            TextColumn::make('payment_method')
                ->label('Method'),
            TextColumn::make('designations.fund.name')
                ->label('Fund')
                ->badge()
                ->color('gray'),
        ];
    }

    protected function exportColumns(): array
    {
        $money = app(MoneyService::class);

        return [
            'Gift date' => fn (Model $gift): ?string => $gift->getAttribute('gift_date')?->toDateString(),
            'Donor' => fn (Model $gift): ?string => $gift->getRelationValue('donor')?->getAttribute('display_name'),
            'Amount' => fn (Model $gift): string => $money->toDecimal((int) $gift->getAttribute('amount_cents')),
            'Tax-deductible' => fn (Model $gift): string => $money->toDecimal((int) $gift->getAttribute('tax_deductible_cents')),
            'Currency' => fn (Model $gift): ?string => $gift->getAttribute('currency'),
            'Payment method' => fn (Model $gift): ?string => $gift->getAttribute('payment_method')?->getLabel(),
            'Check number' => fn (Model $gift): ?string => $gift->getAttribute('check_number'),
            'Funds' => fn (Model $gift): string => $gift->getRelationValue('designations')->map(fn (Model $row): ?string => $row->getRelationValue('fund')?->getAttribute('name'))->join('; '),
        ];
    }
}
