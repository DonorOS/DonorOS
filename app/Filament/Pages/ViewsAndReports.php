<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Enums\Ability;
use App\Filament\Concerns\RequiresAbility;
use App\Filament\Extensions\ExtensionParts;
use App\Filament\Pages\Reports\ActiveDonors;
use App\Filament\Pages\Reports\ExpiringCards;
use App\Filament\Pages\Reports\FirstTimeDonors;
use App\Filament\Pages\Reports\Lybunt;
use App\Filament\Pages\Reports\MajorDonors;
use App\Filament\Pages\Reports\OpenPledges;
use App\Filament\Pages\Reports\OperationalView;
use App\Filament\Pages\Reports\RecurringAttention;
use App\Filament\Pages\Reports\UnacknowledgedGifts;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;

/**
 * The hub of pinned operational views. Each opens in one click and exports
 * as CSV.
 */
final class ViewsAndReports extends Page
{
    use RequiresAbility;

    /**
     * The pinned views, in the order they are shown.
     *
     * @var list<class-string<OperationalView>>
     */
    public const array VIEWS = [
        ActiveDonors::class,
        MajorDonors::class,
        FirstTimeDonors::class,
        Lybunt::class,
        RecurringAttention::class,
        ExpiringCards::class,
        UnacknowledgedGifts::class,
        OpenPledges::class,
    ];

    protected static ?string $title = 'Views & Reports';

    protected static ?string $slug = 'reports';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChartBar;

    protected static ?int $navigationSort = 5;

    protected string $view = 'filament.app.reports.hub';

    protected static function ability(): Ability
    {
        return Ability::ViewReports;
    }

    /**
     * Stay highlighted in the sidebar while one of the views is open.
     */
    public static function getNavigationItemActiveRoutePattern(): string
    {
        return self::getRouteName().'*';
    }

    public function getSubheading(): string
    {
        return 'Pinned views of the people and gifts that need attention.';
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        return [
            'views' => array_map(fn (string $view): array => [
                'title' => $view::getNavigationLabel(),
                'description' => $view::description(),
                'icon' => $view::getNavigationIcon(),
                'class' => $view,
                'url' => $view::getUrl(),
            ], self::VIEWS),
            'extensionCards' => app(ExtensionParts::class)->reportCards(),
        ];
    }
}
