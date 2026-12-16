<?php

declare(strict_types=1);

namespace App\Filament\Pages\Reports;

use App\Services\Views\OperationalViewService;
use BackedEnum;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

final class FirstTimeDonors extends DonorView
{
    protected static ?string $title = 'First-Time Donors';

    protected static ?string $slug = 'reports/first-time-donors';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedSparkles;

    public static function description(): string
    {
        return 'Donors whose first gift came in the last twelve months and is not yet on a receipt.';
    }

    public static function records(): Builder
    {
        return app(OperationalViewService::class)->firstTimeDonorsNotReceipted();
    }

    public function table(Table $table): Table
    {
        // Whoever has waited longest comes first.
        return parent::table($table)
            ->defaultSort('first_gift_on')
            ->emptyStateHeading('Every first-time donor has a receipt');
    }

    protected function periodLabel(): string
    {
        return 'Last 12 months';
    }

    protected function columns(): array
    {
        $columns = parent::columns();

        array_splice($columns, 3, 0, [
            TextColumn::make('first_gift_on')
                ->label('First gift')
                ->date('M j, Y')
                ->sortable(),
        ]);

        return $columns;
    }

    protected function exportColumns(): array
    {
        $columns = parent::exportColumns();

        return [
            ...array_slice($columns, 0, 4, true),
            'First gift' => fn (Model $donor): ?string => filled($donor->getAttribute('first_gift_on')) ? substr((string) $donor->getAttribute('first_gift_on'), 0, 10) : null,
            ...array_slice($columns, 4, null, true),
        ];
    }
}
