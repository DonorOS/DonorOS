<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use BackedEnum;
use Filament\Panel;
use Filament\Support\Icons\Heroicon;

final class Home extends PlaceholderPage
{
    protected static ?string $title = 'Home';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedHome;

    protected static ?int $navigationSort = 1;

    public static function getRoutePath(Panel $panel): string
    {
        return '/';
    }

    protected function description(): string
    {
        return 'An overview of giving activity will appear here.';
    }
}
