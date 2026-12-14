<?php

declare(strict_types=1);

use App\Actions\Gifts\Data\DesignationData;
use App\Actions\Gifts\Data\SoftCreditData;
use App\Actions\Gifts\ReverseGiftAction;
use App\Enums\ReversalReason;
use App\Enums\SoftCreditType;
use App\Models\Campaign;
use App\Models\Constituent;
use App\Models\Fund;
use App\Services\Giving\Data\Period;
use App\Services\Giving\RevenueService;
use Tests\Fixtures\SampleLedger;

it('totals revenue from posted entries, net of reversals', function () {
    SampleLedger::create();

    $revenue = app(RevenueService::class)->total(Period::year(2026));

    expect($revenue->all())->toBe(['USD' => 700_000]);
});

it('counts a gift once however many soft credits and designations it has', function () {
    $donor = Constituent::factory()->organization()->create();
    $general = Fund::factory()->create();
    $building = Fund::factory()->create();
    recordGift(
        $donor,
        500_000,
        designations: [new DesignationData($general, 300_000), new DesignationData($building, 200_000)],
        softCredits: [
            new SoftCreditData(Constituent::factory()->create(), SoftCreditType::DafAdvisor),
            new SoftCreditData(Constituent::factory()->create(), SoftCreditType::HouseholdMember),
            new SoftCreditData(Constituent::factory()->create(), SoftCreditType::Solicitor),
        ],
    );

    $revenue = app(RevenueService::class)->total(Period::allTime());

    expect($revenue->all())->toBe(['USD' => 500_000]);
});

it('leaves drafts out of revenue', function () {
    $donor = Constituent::factory()->create();
    recordGift($donor, 10_000);
    recordGift($donor, 99_900, asDraft: true);

    $revenue = app(RevenueService::class)->total(Period::allTime());

    expect($revenue->all())->toBe(['USD' => 10_000]);
});

it('totals revenue by fund, and the funds add up to revenue', function () {
    $ledger = SampleLedger::create();

    $byFund = app(RevenueService::class)->byFund(Period::year(2026));

    expect($byFund->pluck('revenueCents', 'fundId')->all())->toBe([
        $ledger->general->id => 660_000,
        $ledger->building->id => 40_000,
    ]);
    expect($byFund->sum('revenueCents'))->toBe(700_000);
});

it('totals a campaign with its appeals at every level', function () {
    $ledger = SampleLedger::create();

    $revenue = app(RevenueService::class);

    expect($revenue->forCampaign($ledger->annualFund)->all())->toBe(['USD' => 645_000])
        ->and($revenue->forCampaign($ledger->springAppeal)->all())->toBe(['USD' => 95_000])
        ->and($revenue->forCampaign($ledger->capitalCampaign)->all())->toBe(['USD' => 40_000]);
});

it('totals every campaign at once as it totals each one', function () {
    $ledger = SampleLedger::create();
    $revenue = app(RevenueService::class);

    $byCampaign = $revenue->byCampaign(Period::allTime());

    expect($byCampaign->keys()->sort()->values()->all())->toBe(
        collect([$ledger->annualFund, $ledger->springAppeal, $ledger->capitalCampaign])
            ->filter(fn (Campaign $campaign): bool => $revenue->forCampaign($campaign)->isNotEmpty())
            ->map(fn (Campaign $campaign): int => $campaign->id)
            ->sort()
            ->values()
            ->all(),
    );

    foreach ([$ledger->annualFund, $ledger->springAppeal, $ledger->capitalCampaign] as $campaign) {
        expect($byCampaign->get($campaign->id)?->all() ?? [])->toBe($revenue->forCampaign($campaign)->all());
    }
});

it('counts the gifts that net to more than zero', function () {
    SampleLedger::create();

    $count = app(RevenueService::class)->giftCount(Period::year(2026));

    expect($count)->toBe(7);
});

it('limits revenue to the period, both ends included', function () {
    $donor = Constituent::factory()->create();
    recordGift($donor, 1_000, giftDate: '2025-12-31');
    recordGift($donor, 2_000, giftDate: '2026-01-01');
    recordGift($donor, 4_000, giftDate: '2026-12-31');
    recordGift($donor, 8_000, giftDate: '2027-01-01');

    $revenue = app(RevenueService::class)->total(Period::year(2026));

    expect($revenue->all())->toBe(['USD' => 6_000]);
});

it('puts a refund in the period it was made in', function () {
    $donor = Constituent::factory()->create();
    $gift = recordGift($donor, 10_000, giftDate: '2025-12-20');
    app(ReverseGiftAction::class)->handle($gift, ReversalReason::Refund, 4_000, '2026-01-05');

    $revenue = app(RevenueService::class);

    expect($revenue->total(Period::year(2025))->all())->toBe(['USD' => 10_000])
        ->and($revenue->total(Period::year(2026))->all())->toBe(['USD' => -4_000])
        ->and($revenue->total(Period::allTime())->all())->toBe(['USD' => 6_000]);
});

it('keeps currencies apart', function () {
    $donor = Constituent::factory()->create();
    recordGift($donor, 10_000);
    recordGift($donor, 7_500, currency: 'CAD');

    $revenue = app(RevenueService::class)->total(Period::allTime());

    expect($revenue->all())->toBe(['CAD' => 7_500, 'USD' => 10_000]);
});

it('keeps archived funds, campaigns, and donors in historical revenue', function () {
    $donor = Constituent::factory()->create();
    $fund = Fund::factory()->create();
    $campaign = Campaign::factory()->create();
    recordGift($donor, 10_000, designations: [new DesignationData($fund, campaign: $campaign)]);

    $donor->forceFill(['archived_at' => now()])->save();
    $fund->forceFill(['archived_at' => now()])->save();
    $campaign->forceFill(['archived_at' => now()])->save();

    $revenue = app(RevenueService::class);
    expect($revenue->total(Period::allTime())->all())->toBe(['USD' => 10_000])
        ->and($revenue->byFund(Period::allTime())->pluck('revenueCents', 'fundId')->all())->toBe([$fund->id => 10_000])
        ->and($revenue->forCampaign($campaign)->all())->toBe(['USD' => 10_000])
        ->and(Fund::query()->active()->count())->toBe(0)
        ->and(Campaign::query()->active()->count())->toBe(0)
        ->and(Constituent::query()->active()->count())->toBe(0);
});
