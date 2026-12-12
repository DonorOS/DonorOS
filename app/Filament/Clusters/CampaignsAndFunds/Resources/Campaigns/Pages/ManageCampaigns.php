<?php

declare(strict_types=1);

namespace App\Filament\Clusters\CampaignsAndFunds\Resources\Campaigns\Pages;

use App\Filament\Clusters\CampaignsAndFunds\CampaignsAndFundsCluster;
use App\Filament\Clusters\CampaignsAndFunds\Resources\Campaigns\CampaignResource;
use App\Models\Campaign;
use App\Services\Giving\RevenueService;
use App\Services\Money\MoneyService;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;
use Filament\Support\Icons\Heroicon;

final class ManageCampaigns extends ManageRecords
{
    protected static string $resource = CampaignResource::class;

    /**
     * @return array<string, string>
     */
    public function getBreadcrumbs(): array
    {
        return [
            CampaignsAndFundsCluster::getUrl() => 'Campaigns & Funds',
            '#' => 'Campaigns',
        ];
    }

    /**
     * What each campaign on the page has raised, in its own currency.
     *
     * @var array<int, int>
     */
    private array $raised = [];

    /**
     * What the campaign and the campaigns beneath it have raised.
     */
    public function raised(Campaign $campaign): int
    {
        return $this->raised[$campaign->id] ??= (int) app(RevenueService::class)
            ->forCampaign($campaign)
            ->get($campaign->currency, 0);
    }

    /**
     * How far the campaign is toward its goal, or null when it has none.
     */
    public function percentOfGoal(Campaign $campaign): ?int
    {
        return $campaign->goal_cents === null
            ? null
            : app(MoneyService::class)->percentOf($this->raised($campaign), $campaign->goal_cents);
    }

    /**
     * @return list<Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->label('New campaign')->icon(Heroicon::Plus)->createAnother(false),
        ];
    }
}
