<?php

declare(strict_types=1);

use App\Actions\Gifts\ReverseGiftAction;
use App\Enums\ReversalReason;
use App\Models\Constituent;
use App\Models\Gift;
use App\Models\OrganizationSetting;
use App\Models\RecurringPlan;
use App\Services\Dashboard\HomeDashboardService;

beforeEach(function () {
    $this->travelTo('2026-12-12 10:00:00');
});

it('reports the year\'s revenue against the annual goal', function () {
    OrganizationSetting::factory()->withGoal(100_000)->create();
    $donor = Constituent::factory()->create();

    recordGift($donor, 40_000, giftDate: '2026-02-01');
    recordGift($donor, 9_950, giftDate: '2026-12-12');
    recordGift($donor, 70_000, giftDate: '2025-12-31');
    recordGift($donor, 80_000, giftDate: '2026-02-01', asDraft: true);
    app(ReverseGiftAction::class)->handle(recordGift($donor, 20_000, giftDate: '2026-03-01'), ReversalReason::Refund, amountCents: 5_000, reversedOn: '2026-03-02');

    $kpis = app(HomeDashboardService::class)->kpis();

    expect($kpis->raisedCents)->toBe(64_950)
        ->and($kpis->goalCents)->toBe(100_000)
        ->and($kpis->goalPercent)->toBe(64)
        ->and($kpis->yearLabel)->toBe('2026')
        ->and($kpis->currency)->toBe('USD');
});

it('has no goal progress until a goal is set', function () {
    recordGift(Constituent::factory()->create(), 40_000, giftDate: '2026-02-01');

    $kpis = app(HomeDashboardService::class)->kpis();

    expect($kpis->raisedCents)->toBe(40_000)
        ->and($kpis->goalCents)->toBeNull()
        ->and($kpis->goalPercent)->toBeNull();
});

it('reports retention, sustainers, and gifts waiting to be acknowledged', function () {
    [$retained, $lapsed, $other] = Constituent::factory()->count(3)->create()->all();

    recordGift($retained, 5_000, giftDate: '2025-05-01');
    recordGift($lapsed, 5_000, giftDate: '2025-05-01');
    recordGift($other, 5_000, giftDate: '2025-05-01');
    recordGift($other, 5_000, giftDate: '2025-06-01');
    acknowledge(recordGift($retained, 5_000, giftDate: '2026-05-01'));
    RecurringPlan::factory()->create(['amount_cents' => 2_500]);

    $kpis = app(HomeDashboardService::class)->kpis();

    expect($kpis->previousDonors)->toBe(3)
        ->and($kpis->retainedDonors)->toBe(1)
        ->and($kpis->retentionPercent)->toBe(33)
        ->and([$kpis->sustainerCount, $kpis->sustainerMonthlyCents])->toBe([1, 2_500])
        ->and($kpis->unacknowledgedCount)->toBe(4);
});

it('has no retention rate when no one gave last year', function () {
    expect(app(HomeDashboardService::class)->kpis()->retentionPercent)->toBeNull();
});

it('lists the latest posted gifts, without drafts or reversals', function () {
    $donor = Constituent::factory()->create();

    $older = recordGift($donor, 1_000, giftDate: '2026-11-01');
    $newer = recordGift($donor, 2_000, giftDate: '2026-12-01');
    recordGift($donor, 3_000, giftDate: '2026-12-10', asDraft: true);
    app(ReverseGiftAction::class)->handle($older, ReversalReason::Refund, reversedOn: '2026-12-11');

    $recent = app(HomeDashboardService::class)->recentGifts();

    expect($recent->map(fn (Gift $gift): int => $gift->id)->all())->toBe([$newer->id, $older->id])
        ->and(app(HomeDashboardService::class)->recentGifts(1)->modelKeys())->toBe([$newer->id]);
});
