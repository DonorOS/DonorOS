<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use BackedEnum;
use Filament\Support\Icons\Heroicon;

final class Settings extends PlaceholderPage
{
    protected static ?string $title = 'Settings';

    protected static ?string $slug = 'settings';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCog6Tooth;

    protected static ?int $navigationSort = 6;

    protected function description(): string
    {
        return 'Organization and workspace settings will be configured here.';
    }
}
