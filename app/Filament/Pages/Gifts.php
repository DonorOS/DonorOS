<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use BackedEnum;
use Filament\Support\Icons\Heroicon;

final class Gifts extends PlaceholderPage
{
    protected static ?string $title = 'Gifts';

    protected static ?string $slug = 'gifts';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedGift;

    protected static ?int $navigationSort = 3;

    protected function description(): string
    {
        return 'Gifts and their soft credits will be recorded here.';
    }
}
