<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Enums\Ability;
use App\Enums\McpTier;
use App\Mcp\Presenters\RecordPresenter;
use App\Services\Giving\Data\Period;
use App\Services\Mcp\GivingSnapshotService;
use App\Services\Money\MoneyService;
use App\Services\Organization\OrganizationSettingsService;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('get_giving_summary')]
#[Title('Get giving summary')]
#[Description(<<<'TEXT'
    What the organization raised in a period, from the ledger: revenue by currency, gift count, donors (new, retained, reactivated, lapsed, and the retention rate), revenue by fund and by campaign, and the same dates a year earlier with the change. Defaults to this fiscal year so far. Revenue is hard credit from posted gifts net of reversals; soft credit is never added.
    TEXT)]
#[IsReadOnly]
#[IsIdempotent]
#[IsOpenWorld(false)]
final class GetGivingSummaryTool extends DonorOsTool
{
    public function tier(): McpTier
    {
        return McpTier::Read;
    }

    public function abilities(): array
    {
        return [Ability::ViewReports];
    }

    public function keptArguments(): array
    {
        return ['start_date', 'end_date'];
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'start_date' => $schema->string()->format('date')->description('The first day, as YYYY-MM-DD. Defaults to the start of this fiscal year.'),
            'end_date' => $schema->string()->format('date')->description('The last day, as YYYY-MM-DD. Defaults to today.'),
        ];
    }

    protected function answer(Request $request): Response|ResponseFactory
    {
        $input = $request->validate([
            'start_date' => ['nullable', 'date_format:Y-m-d'],
            'end_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:start_date'],
        ]);

        $organization = app(OrganizationSettingsService::class);
        $snapshot = app(GivingSnapshotService::class);
        $presenter = app(RecordPresenter::class);
        $money = app(MoneyService::class);

        $default = $organization->fiscalYearToDate();
        $period = Period::between($input['start_date'] ?? (string) $default->from, $input['end_date'] ?? (string) $default->to);

        if (CarbonImmutable::parse((string) $period->from)->addYears(10)->lt(CarbonImmutable::parse((string) $period->to))) {
            return Response::error('Ask for ten years or fewer at a time.');
        }

        $earlier = $snapshot->yearEarlier($period);
        $revenue = $snapshot->revenue($period);
        $earlierRevenue = $snapshot->revenue($earlier);
        $donors = $snapshot->donors($period);
        $currency = $organization->currency();
        $now = $revenue->get($currency, 0);
        $before = $earlierRevenue->get($currency, 0);

        return Response::structured([
            'period' => ['from' => $period->from, 'to' => $period->to],
            'currency' => $currency,
            'revenue' => $presenter->totals($revenue),
            'gift_count' => $snapshot->giftCount($period),
            'donors' => [
                'gave' => $donors->currentDonors,
                'new' => $donors->newDonors,
                'retained' => $donors->retainedDonors,
                'reactivated' => $donors->reactivatedDonors,
                'lapsed' => $donors->lapsedDonors,
                'gave_a_year_earlier' => $donors->previousDonors,
                'retention_rate_percent' => $donors->previousDonors === 0 ? null : $money->percentOf($donors->retainedDonors, $donors->previousDonors),
            ],
            'by_fund' => $snapshot->byFund($period)->map(fn (array $row): array => [
                'fund_id' => $row['revenue']->fundId,
                'fund' => $row['fund']?->name,
                'currency' => $row['revenue']->currency,
                ...$presenter->money('revenue', $row['revenue']->revenueCents, $row['revenue']->currency),
            ])->all(),
            'by_campaign' => $snapshot->byCampaign($period)->take(25)->map(fn (array $row): array => [
                'campaign_id' => $row['campaign']->id,
                'campaign' => $row['campaign']->name,
                'raised' => $presenter->totals($row['raised']),
            ])->all(),
            'a_year_earlier' => [
                'period' => ['from' => $earlier->from, 'to' => $earlier->to],
                'revenue' => $presenter->totals($earlierRevenue),
                'gift_count' => $snapshot->giftCount($earlier),
            ],
            'change_in_'.strtolower($currency) => [
                ...$presenter->money('revenue_change', $now - $before, $currency),
                'percent' => $before <= 0 ? null : intdiv(($now - $before) * 100, $before),
            ],
        ]);
    }
}
