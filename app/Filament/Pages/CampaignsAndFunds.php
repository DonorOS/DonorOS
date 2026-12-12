<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use BackedEnum;
use Filament\Support\Icons\Heroicon;

final class CampaignsAndFunds extends PlaceholderPage
{
    protected static ?string $title = 'Campaigns & Funds';

    protected static ?string $slug = 'campaigns';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedMegaphone;

    protected static ?int $navigationSort = 4;

    protected function description(): string
    {
        return 'Campaigns and the funds that gifts are designated to will be organized here.';
    }
}
