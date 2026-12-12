<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use BackedEnum;
use Filament\Support\Icons\Heroicon;

final class ViewsAndReports extends PlaceholderPage
{
    protected static ?string $title = 'Views & Reports';

    protected static ?string $slug = 'reports';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChartBar;

    protected static ?int $navigationSort = 5;

    protected function description(): string
    {
        return 'Saved views and reports will be available here.';
    }
}
