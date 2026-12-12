<?php

declare(strict_types=1);

namespace App\Filament\Clusters\CampaignsAndFunds\Resources\Funds\Pages;

use App\Filament\Clusters\CampaignsAndFunds\CampaignsAndFundsCluster;
use App\Filament\Clusters\CampaignsAndFunds\Resources\Funds\FundResource;
use App\Models\Fund;
use App\Services\Giving\Data\FundRevenue;
use App\Services\Giving\Data\Period;
use App\Services\Giving\RevenueService;
use App\Services\Organization\OrganizationSettingsService;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;
use Filament\Support\Icons\Heroicon;

final class ManageFunds extends ManageRecords
{
    protected static string $resource = FundResource::class;

    /**
     * @return array<string, string>
     */
    public function getBreadcrumbs(): array
    {
        return [
            CampaignsAndFundsCluster::getUrl() => 'Campaigns & Funds',
            '#' => 'Funds',
        ];
    }

    /**
     * Revenue by fund id in the base currency, read once for each period.
     *
     * @var array<string, array<int, int>>
     */
    private array $raised = [];

    public function raisedThisYear(Fund $fund): int
    {
        return $this->raised('year', app(OrganizationSettingsService::class)->fiscalYearToDate())[$fund->id] ?? 0;
    }

    public function raisedLifetime(Fund $fund): int
    {
        return $this->raised('lifetime', Period::allTime())[$fund->id] ?? 0;
    }

    /**
     * @return list<Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->label('New fund')->icon(Heroicon::Plus)->createAnother(false),
        ];
    }

    /**
     * @return array<int, int>
     */
    private function raised(string $key, Period $period): array
    {
        $currency = app(OrganizationSettingsService::class)->currency();

        return $this->raised[$key] ??= app(RevenueService::class)
            ->byFund($period)
            ->filter(fn (FundRevenue $row): bool => $row->currency === $currency)
            ->mapWithKeys(fn (FundRevenue $row): array => [$row->fundId => $row->revenueCents])
            ->all();
    }
}
