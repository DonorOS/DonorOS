<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use BackedEnum;
use Filament\Support\Icons\Heroicon;

final class PeopleAndHouseholds extends PlaceholderPage
{
    protected static ?string $title = 'People & Households';

    protected static ?string $slug = 'people';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUserGroup;

    protected static ?int $navigationSort = 2;

    protected function description(): string
    {
        return 'Individuals and the households they belong to will be managed here.';
    }
}
