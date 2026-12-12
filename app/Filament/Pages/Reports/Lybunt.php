<?php

declare(strict_types=1);

namespace App\Filament\Pages\Reports;

use App\Services\Views\OperationalViewService;
use BackedEnum;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;

final class Lybunt extends DonorView
{
    protected static ?string $title = 'LYBUNT';

    protected static ?string $slug = 'reports/lybunt';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClock;

    public static function description(): string
    {
        return 'Donors who gave last fiscal year but not yet this one.';
    }

    public static function records(): Builder
    {
        return app(OperationalViewService::class)->lybunt();
    }

    protected function periodLabel(): string
    {
        return 'Gave last year';
    }
}
