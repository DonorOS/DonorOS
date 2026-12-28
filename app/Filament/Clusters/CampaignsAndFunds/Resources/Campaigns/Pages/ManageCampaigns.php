<?php

declare(strict_types=1);

namespace App\Filament\Clusters\CampaignsAndFunds\Resources\Campaigns\Pages;

use App\Actions\Campaigns\Data\CampaignData;
use App\Actions\Campaigns\ManageCampaignsAction;
use App\Enums\Ability;
use App\Filament\Clusters\CampaignsAndFunds\CampaignsAndFundsCluster;
use App\Filament\Clusters\CampaignsAndFunds\Resources\Campaigns\CampaignResource;
use App\Filament\Concerns\ReportsInvariantViolations;
use App\Models\Campaign;
use App\Services\Giving\RevenueService;
use App\Services\Money\MoneyService;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Gate;

final class ManageCampaigns extends ManageRecords
{
    use ReportsInvariantViolations;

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
            CreateAction::make()
                ->label('New campaign')
                ->icon(Heroicon::Plus)
                ->createAnother(false)
                ->using(fn (array $data, CreateAction $action): Campaign => $this->save($action, $data)),
        ];
    }

    /**
     * Save what the form holds through the action, for a new campaign or
     * for one on file. A rule that refuses it is shown, and the form stays
     * open.
     *
     * The ability is checked here as well as on the buttons, because a
     * browser can call a page's public method without pressing one.
     *
     * @param  array<string, mixed>  $data
     */
    public function save(Action $action, array $data, ?Campaign $campaign = null): Campaign
    {
        Gate::authorize(Ability::ManageCampaignsAndFunds);

        $campaigns = app(ManageCampaignsAction::class);

        $campaignData = new CampaignData(
            name: (string) ($data['name'] ?? ''),
            code: filled($data['code'] ?? null) ? (string) $data['code'] : null,
            parent: blank($data['parent_id'] ?? null) ? null : Campaign::query()->whereKey($data['parent_id'])->firstOrFail(),
            startsOn: filled($data['starts_on'] ?? null) ? (string) $data['starts_on'] : null,
            endsOn: filled($data['ends_on'] ?? null) ? (string) $data['ends_on'] : null,
            goalCents: is_int($data['goal_cents'] ?? null) ? $data['goal_cents'] : null,
            description: filled($data['description'] ?? null) ? (string) $data['description'] : null,
        );

        return $this->attempt($action, fn (): Campaign => $campaign === null
            ? $campaigns->create($campaignData)
            : $campaigns->update($campaign, $campaignData));
    }
}
