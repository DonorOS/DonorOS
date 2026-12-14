<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Enums\Ability;
use App\Enums\McpTier;
use App\Mcp\Presenters\RecordPresenter;
use App\Models\Campaign;
use App\Models\Fund;
use App\Services\Giving\Data\FundRevenue;
use App\Services\Giving\Data\Period;
use App\Services\Giving\RevenueService;
use App\Services\Organization\OrganizationSettingsService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('list_funds_and_campaigns')]
#[Title('List funds and campaigns')]
#[Description(<<<'TEXT'
    The funds gifts are designated to, with whether each is restricted and what it raised this fiscal year, and the campaigns and their appeals, with dates, goal, and what each raised in all. Use the ids to filter list_gifts, find_lapsed_donors, or a draft gift. Archived ones are left out unless asked for.
    TEXT)]
#[IsReadOnly]
#[IsIdempotent]
#[IsOpenWorld(false)]
final class ListFundsAndCampaignsTool extends DonorOsTool
{
    private const int MOST = 50;

    public function tier(): McpTier
    {
        return McpTier::Read;
    }

    public function abilities(): array
    {
        return [Ability::ViewCampaignsAndFunds];
    }

    public function keptArguments(): array
    {
        return ['include_archived'];
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'include_archived' => $schema->boolean()->description('Include archived funds and campaigns. Defaults to false.'),
        ];
    }

    protected function answer(Request $request): ResponseFactory
    {
        $input = $request->validate(['include_archived' => ['nullable', 'boolean']]);
        $archived = (bool) ($input['include_archived'] ?? false);

        $organization = app(OrganizationSettingsService::class);
        $revenue = app(RevenueService::class);
        $presenter = app(RecordPresenter::class);
        $currency = $organization->currency();

        /** @var Collection<int, int> $fundRevenue */
        $fundRevenue = $revenue->byFund($organization->fiscalYearToDate())
            ->filter(fn (FundRevenue $row): bool => $row->currency === $currency)
            ->mapWithKeys(fn (FundRevenue $row): array => [$row->fundId => $row->revenueCents]);
        $campaignRaised = $revenue->byCampaign(Period::allTime());

        $funds = Fund::query()->when(! $archived, fn (Builder $query) => $query->active())->orderBy('name')->orderBy('id');
        $campaigns = Campaign::query()->when(! $archived, fn (Builder $query) => $query->active())->with('parent')->orderBy('name')->orderBy('id');
        $default = $organization->current()->default_fund_id;

        return Response::structured([
            'currency' => $currency,
            'this_fiscal_year' => $organization->fiscalYearLabel(),
            'funds_in_all' => (clone $funds)->count(),
            'funds' => $funds->limit(self::MOST)->get()->map(fn (Fund $fund): array => [
                'id' => $fund->id,
                'name' => $fund->name,
                'code' => $fund->code,
                'restriction' => $fund->restriction->value,
                'is_default' => $fund->id === $default,
                'archived' => $fund->archived_at !== null,
                ...$presenter->money('raised_this_fiscal_year', $fundRevenue->get($fund->id, 0), $currency),
            ])->all(),
            'campaigns_in_all' => (clone $campaigns)->count(),
            'campaigns' => $campaigns->limit(self::MOST)->get()->map(fn (Campaign $campaign): array => [
                'id' => $campaign->id,
                'name' => $campaign->name,
                'code' => $campaign->code,
                'appeal_of' => $campaign->parent?->name,
                'starts_on' => $campaign->starts_on?->toDateString(),
                'ends_on' => $campaign->ends_on?->toDateString(),
                ...($campaign->goal_cents === null ? ['goal_cents' => null] : $presenter->money('goal', $campaign->goal_cents, $campaign->currency)),
                'raised_in_all' => $presenter->totals($campaignRaised->get($campaign->id, new Collection)),
                'archived' => $campaign->archived_at !== null,
            ])->all(),
            'review_url' => route('filament.app.campaigns'),
        ]);
    }
}
