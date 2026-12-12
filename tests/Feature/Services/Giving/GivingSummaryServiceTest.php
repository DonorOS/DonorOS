<?php

declare(strict_types=1);

use App\Actions\Gifts\Data\SoftCreditData;
use App\Actions\Gifts\ReverseGiftAction;
use App\Actions\Households\ManageHouseholdMembersAction;
use App\Enums\HouseholdRole;
use App\Enums\ReversalReason;
use App\Enums\SoftCreditType;
use App\Models\Constituent;
use App\Services\Giving\Data\Period;
use App\Services\Giving\GivingSummaryService;
use App\Services\Giving\RevenueService;
use Tests\Fixtures\SampleLedger;

it('totals a constituent\'s hard credit and soft credit separately', function () {
    $ledger = SampleLedger::create();

    $summaries = app(GivingSummaryService::class);
    $elena = $summaries->forConstituent($ledger->elena)->get('USD');
    $david = $summaries->forConstituent($ledger->david)->get('USD');

    expect($elena->hardCreditCents)->toBe(105_000)
        ->and($elena->softCreditCents)->toBe(500_000)
        ->and($elena->recognitionCents)->toBe(605_000)
        ->and($david->hardCreditCents)->toBe(40_000)
        ->and($david->softCreditCents)->toBe(525_000)
        ->and($david->recognitionCents)->toBe(565_000);
});

it('gives the donor of record the hard credit, not the person soft-credited', function () {
    $ledger = SampleLedger::create();

    $summaries = app(GivingSummaryService::class);
    $sponsor = $summaries->forConstituent($ledger->dafSponsor)->get('USD');
    $employer = $summaries->forConstituent($ledger->employer)->get('USD');

    expect($sponsor->hardCreditCents)->toBe(500_000)
        ->and($sponsor->softCreditCents)->toBe(0)
        ->and($employer->hardCreditCents)->toBe(25_000)
        ->and($employer->softCreditCents)->toBe(0);
});

it('adds hard credit across every donor up to revenue, with soft credit left out', function () {
    $ledger = SampleLedger::create();
    $summaries = app(GivingSummaryService::class);

    $hardCredit = collect([$ledger->elena, $ledger->david, $ledger->sam, $ledger->employer, $ledger->dafSponsor])
        ->sum(fn (Constituent $donor): int => $summaries->forConstituent($donor)->get('USD')->hardCreditCents);

    expect($hardCredit)->toBe(700_000)
        ->and(app(RevenueService::class)->total(Period::allTime())->get('USD'))->toBe(700_000);
});

it('counts the gifts that net to more than zero and dates the first and last of them', function () {
    $ledger = SampleLedger::create();

    $elena = app(GivingSummaryService::class)->forConstituent($ledger->elena)->get('USD');

    expect($elena->giftCount)->toBe(2)
        ->and($elena->firstGiftOn->format('Y-m-d'))->toBe('2026-03-01')
        ->and($elena->lastGiftOn->format('Y-m-d'))->toBe('2026-06-01');
});

it('totals a household from its members\' gifts without counting any gift twice', function () {
    $ledger = SampleLedger::create();

    $household = app(GivingSummaryService::class)->forHousehold($ledger->household)->get('USD');

    expect($household->hardCreditCents)->toBe(145_000)
        ->and($household->softCreditCents)->toBe(525_000)
        ->and($household->recognitionCents)->toBe(670_000)
        ->and($household->giftCount)->toBe(4);
});

it('credits a household once for a gift that soft-credits two of its members', function () {
    $ledger = SampleLedger::create();

    $household = app(GivingSummaryService::class)->forHousehold($ledger->household, Period::between('2026-05-05', '2026-05-05'))->get('USD');

    expect($household->hardCreditCents)->toBe(0)
        ->and($household->softCreditCents)->toBe(500_000);
});

it('ignores a soft credit to one household member on another member\'s gift', function () {
    $elena = Constituent::factory()->create();
    $david = Constituent::factory()->inHousehold($elena->household, HouseholdRole::Spouse)->create();
    recordGift($elena, 10_000, softCredits: [new SoftCreditData($david, SoftCreditType::HouseholdMember)]);

    $household = app(GivingSummaryService::class)->forHousehold($elena->household)->get('USD');

    expect($household->hardCreditCents)->toBe(10_000)
        ->and($household->softCreditCents)->toBe(0);
});

it('adds partial soft credits to two household members up to the gift amount', function (int $firstCents, int $secondCents, int $expectedCents) {
    $elena = Constituent::factory()->create();
    $david = Constituent::factory()->inHousehold($elena->household, HouseholdRole::Spouse)->create();
    recordGift(Constituent::factory()->organization()->create(), 10_000, softCredits: [
        new SoftCreditData($elena, SoftCreditType::Solicitor, $firstCents),
        new SoftCreditData($david, SoftCreditType::Solicitor, $secondCents),
    ]);

    $household = app(GivingSummaryService::class)->forHousehold($elena->household)->get('USD');

    expect($household->softCreditCents)->toBe($expectedCents);
})->with([
    'credits within the gift are added' => [3_000, 4_000, 7_000],
    'credits beyond the gift are capped at it' => [8_000, 6_000, 10_000],
]);

it('nets a refund out of hard credit and soft credit alike', function () {
    $advisor = Constituent::factory()->create();
    $sponsor = Constituent::factory()->organization()->create();
    $grant = recordGift($sponsor, 10_000, softCredits: [new SoftCreditData($advisor, SoftCreditType::DafAdvisor)]);
    app(ReverseGiftAction::class)->handle($grant, ReversalReason::Refund, 4_000);

    $summaries = app(GivingSummaryService::class);

    expect($summaries->forConstituent($sponsor)->get('USD')->hardCreditCents)->toBe(6_000)
        ->and($summaries->forConstituent($advisor)->get('USD')->softCreditCents)->toBe(6_000)
        ->and($summaries->forHousehold($advisor->household)->get('USD')->softCreditCents)->toBe(6_000);
});

it('leaves a gift that was reversed in full out of the gift count and dates', function () {
    $donor = Constituent::factory()->create();
    $kept = recordGift($donor, 5_000, giftDate: '2026-02-01');
    $returned = recordGift($donor, 9_000, giftDate: '2026-09-01');
    app(ReverseGiftAction::class)->handle($returned, ReversalReason::ReturnedPayment);

    $summary = app(GivingSummaryService::class)->forConstituent($donor)->get('USD');

    expect($summary->hardCreditCents)->toBe(5_000)
        ->and($summary->giftCount)->toBe(1)
        ->and($summary->lastGiftOn->format('Y-m-d'))->toBe($kept->gift_date->format('Y-m-d'));
});

it('follows a member to the household they are in now', function () {
    $elena = Constituent::factory()->create();
    $david = Constituent::factory()->create();
    $formerHousehold = $david->household;
    recordGift($david, 10_000);

    app(ManageHouseholdMembersAction::class)->add($elena->household, $david, HouseholdRole::Spouse);

    $summaries = app(GivingSummaryService::class);
    expect($summaries->forHousehold($elena->household)->get('USD')->hardCreditCents)->toBe(10_000)
        ->and($summaries->forHousehold($formerHousehold)->all())->toBe([]);
});

it('keeps an archived member\'s gifts in the household total', function () {
    $elena = Constituent::factory()->create();
    $david = Constituent::factory()->inHousehold($elena->household, HouseholdRole::Spouse)->create();
    recordGift($elena, 10_000);
    recordGift($david, 2_500);

    $david->forceFill(['archived_at' => now()])->save();

    $household = app(GivingSummaryService::class)->forHousehold($elena->household)->get('USD');
    expect($household->hardCreditCents)->toBe(12_500);
});

it('limits the summary to a period', function () {
    $donor = Constituent::factory()->create();
    recordGift($donor, 1_000, giftDate: '2025-06-01');
    recordGift($donor, 2_000, giftDate: '2026-06-01');

    $summary = app(GivingSummaryService::class)->forConstituent($donor, Period::year(2026))->get('USD');

    expect($summary->hardCreditCents)->toBe(2_000)
        ->and($summary->giftCount)->toBe(1);
});

it('returns nothing for someone with no giving', function () {
    $constituent = Constituent::factory()->create();

    $summaries = app(GivingSummaryService::class)->forConstituent($constituent);

    expect($summaries->all())->toBe([]);
});

it('leaves draft gifts and their soft credits out', function () {
    $donor = Constituent::factory()->create();
    $credited = Constituent::factory()->create();
    recordGift($donor, 10_000, asDraft: true, softCredits: [new SoftCreditData($credited, SoftCreditType::Solicitor)]);

    $summaries = app(GivingSummaryService::class);

    expect($summaries->forConstituent($donor)->all())->toBe([])
        ->and($summaries->forConstituent($credited)->all())->toBe([]);
});

it('totals the stored tax-deductible amounts of hard-credited gifts, net of reversals', function () {
    [$primary, $spouse] = couple();
    $employer = Constituent::factory()->organization()->create();
    recordGift($primary, 20_000, fairMarketValueCents: 5_000);
    recordGift($spouse, 10_000, taxDeductibleCents: 0);
    recordGift($employer, 30_000, softCredits: [new SoftCreditData($primary, SoftCreditType::EmployerMatch)]);
    app(ReverseGiftAction::class)->handle(recordGift($primary, 8_000), ReversalReason::Refund, amountCents: 2_000);

    $summaries = app(GivingSummaryService::class);

    expect($summaries->forConstituent($primary)->get('USD')?->taxDeductibleCents)->toBe(21_000)
        ->and($summaries->forConstituent($spouse)->get('USD')?->taxDeductibleCents)->toBe(0)
        ->and($summaries->forHousehold($primary->household)->get('USD')?->taxDeductibleCents)->toBe(21_000)
        ->and($summaries->forHousehold($primary->household)->get('USD')?->hardCreditCents)->toBe(36_000);
});
