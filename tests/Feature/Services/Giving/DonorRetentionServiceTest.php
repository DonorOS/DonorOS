<?php

declare(strict_types=1);

use App\Actions\Gifts\Data\SoftCreditData;
use App\Actions\Gifts\ReverseGiftAction;
use App\Enums\ReversalReason;
use App\Enums\SoftCreditType;
use App\Models\Constituent;
use App\Services\Giving\Data\Period;
use App\Services\Giving\DonorRetentionService;

it('measures retention from one year to the next', function () {
    [$retainedA, $retainedB, $retainedC, $lapsed, $bounced, $reactivated, $newA, $newB, $draftOnly] = Constituent::factory()->count(9)->create()->all();
    recordGift($retainedA, 10_000, giftDate: '2025-02-01');
    recordGift($retainedA, 10_000, giftDate: '2026-02-01');
    recordGift($retainedB, 5_000, giftDate: '2025-12-31');
    recordGift($retainedB, 5_000, giftDate: '2026-01-01');
    recordGift($retainedC, 2_500, giftDate: '2025-03-10');
    recordGift($retainedC, 2_500, giftDate: '2025-09-10');
    recordGift($retainedC, 2_500, giftDate: '2026-03-10');
    recordGift($lapsed, 40_000, giftDate: '2025-06-15');
    recordGift($bounced, 15_000, giftDate: '2025-06-15');
    $returned = recordGift($bounced, 15_000, giftDate: '2026-06-15');
    app(ReverseGiftAction::class)->handle($returned, ReversalReason::ReturnedPayment, reversedOn: '2026-06-20');
    recordGift($reactivated, 20_000, giftDate: '2024-11-11');
    recordGift($reactivated, 20_000, giftDate: '2026-11-11');
    recordGift($newA, 1_000, giftDate: '2026-04-04');
    recordGift($newB, 1_000, giftDate: '2026-12-31');
    recordGift($draftOnly, 99_900, giftDate: '2026-05-05', asDraft: true);

    $retention = app(DonorRetentionService::class)->forYear(2026);

    expect($retention->year)->toBe(2026)
        ->and($retention->previousDonors)->toBe(5)
        ->and($retention->currentDonors)->toBe(6)
        ->and($retention->retainedDonors)->toBe(3)
        ->and($retention->newDonors)->toBe(2)
        ->and($retention->lapsedDonors)->toBe(2)
        ->and($retention->reactivatedDonors)->toBe(1)
        ->and($retention->rate)->toBe(0.6);
});

it('counts the earlier period\'s donors and those who gave again, as between() does, without the rest of the history', function () {
    [$retained, $lapsed, $bounced, $reactivated, $new] = Constituent::factory()->count(5)->create()->all();
    recordGift($retained, 10_000, giftDate: '2025-02-01');
    recordGift($retained, 10_000, giftDate: '2026-02-01');
    recordGift($lapsed, 40_000, giftDate: '2025-06-15');
    recordGift($bounced, 15_000, giftDate: '2025-06-15');
    $returned = recordGift($bounced, 15_000, giftDate: '2026-06-15');
    app(ReverseGiftAction::class)->handle($returned, ReversalReason::ReturnedPayment, reversedOn: '2026-06-20');
    recordGift($reactivated, 20_000, giftDate: '2024-11-11');
    recordGift($reactivated, 20_000, giftDate: '2026-11-11');
    recordGift($new, 1_000, giftDate: '2026-04-04');
    $service = app(DonorRetentionService::class);

    $retained = $service->retained(Period::year(2025), Period::year(2026));
    $full = $service->between(Period::year(2025), Period::year(2026));

    expect([$retained->previousDonors, $retained->retainedDonors])->toBe([3, 1])
        ->and([$retained->previousDonors, $retained->retainedDonors])->toBe([$full->previousDonors, $full->retainedDonors]);
});

it('reports no rate when nobody gave the year before', function () {
    recordGift(Constituent::factory()->create(), 10_000, giftDate: '2026-02-01');

    $retention = app(DonorRetentionService::class)->forYear(2026);

    expect($retention->previousDonors)->toBe(0)
        ->and($retention->newDonors)->toBe(1)
        ->and($retention->rate)->toBeNull();
});

it('does not count a person who is only soft-credited as a donor', function () {
    $advisor = Constituent::factory()->create();
    $sponsor = Constituent::factory()->organization()->create();
    recordGift($sponsor, 500_000, giftDate: '2025-05-05', softCredits: [new SoftCreditData($advisor, SoftCreditType::DafAdvisor)]);
    recordGift($sponsor, 500_000, giftDate: '2026-05-05', softCredits: [new SoftCreditData($advisor, SoftCreditType::DafAdvisor)]);

    $retention = app(DonorRetentionService::class)->forYear(2026);

    expect($retention->previousDonors)->toBe(1)
        ->and($retention->currentDonors)->toBe(1)
        ->and($retention->retainedDonors)->toBe(1);
});

it('counts a donor who gives in two currencies once', function () {
    $donor = Constituent::factory()->create();
    recordGift($donor, 10_000, giftDate: '2025-02-01');
    recordGift($donor, 10_000, giftDate: '2025-02-01', currency: 'CAD');
    recordGift($donor, 10_000, giftDate: '2026-02-01', currency: 'CAD');

    $retention = app(DonorRetentionService::class)->forYear(2026);

    expect($retention->previousDonors)->toBe(1)
        ->and($retention->currentDonors)->toBe(1)
        ->and($retention->retainedDonors)->toBe(1)
        ->and($retention->rate)->toBe(1.0);
});

it('measures retention between any two periods, such as fiscal years', function () {
    [$retained, $lapsed, $new] = Constituent::factory()->count(3)->create()->all();
    recordGift($retained, 5_000, giftDate: '2025-08-01');
    recordGift($retained, 5_000, giftDate: '2026-07-01');
    recordGift($lapsed, 5_000, giftDate: '2026-06-30');
    recordGift($new, 5_000, giftDate: '2026-12-01');

    $retention = app(DonorRetentionService::class)->between(
        Period::between('2025-07-01', '2026-06-30'),
        Period::between('2026-07-01', '2027-06-30'),
    );

    expect([$retention->previousDonors, $retention->currentDonors, $retention->retainedDonors, $retention->newDonors])->toBe([2, 2, 1, 1])
        ->and($retention->rate)->toBe(0.5);
});
