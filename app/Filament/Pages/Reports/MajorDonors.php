<?php

declare(strict_types=1);

namespace App\Filament\Pages\Reports;

use App\Services\Money\MoneyService;
use App\Services\Organization\OrganizationSettingsService;
use App\Services\Views\OperationalViewService;
use BackedEnum;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;

final class MajorDonors extends DonorView
{
    protected static ?string $title = 'Major Donors';

    protected static ?string $slug = 'reports/major-donors';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedStar;

    public static function description(): string
    {
        $threshold = app(MoneyService::class)->formatCompact(
            OperationalViewService::MAJOR_DONOR_CENTS,
            app(OrganizationSettingsService::class)->currency(),
        );

        return "Donors who gave {$threshold} or more in the last twelve months.";
    }

    public static function records(): Builder
    {
        return app(OperationalViewService::class)->majorDonors();
    }

    protected function periodLabel(): string
    {
        return 'Last 12 months';
    }
}
