<?php

declare(strict_types=1);

namespace App\Filament\Pages\Reports;

use App\Services\Views\OperationalViewService;
use BackedEnum;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;

final class ActiveDonors extends DonorView
{
    protected static ?string $title = 'All Active Donors';

    protected static ?string $slug = 'reports/active-donors';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUsers;

    public static function description(): string
    {
        return 'Everyone who has given since the start of last fiscal year.';
    }

    public static function records(): Builder
    {
        return app(OperationalViewService::class)->activeDonors();
    }

    protected function periodLabel(): string
    {
        return 'Since last fiscal year began';
    }
}
