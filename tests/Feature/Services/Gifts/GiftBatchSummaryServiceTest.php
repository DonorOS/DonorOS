<?php

declare(strict_types=1);

use App\Actions\Gifts\Data\DesignationData;
use App\Models\Constituent;
use App\Models\Fund;
use App\Models\GiftBatch;
use App\Services\Gifts\Data\FundSubtotal;
use App\Services\Gifts\GiftBatchSummaryService;

it('counts and totals the gifts in a batch against its control totals', function () {
    $batch = GiftBatch::factory()->expecting(3, 45_000)->create();
    recordGift(Constituent::factory()->create(), 10_000, batch: $batch);
    recordGift(Constituent::factory()->create(), 15_000, batch: $batch);
    recordGift(Constituent::factory()->create(), 99_900);

    $summary = app(GiftBatchSummaryService::class)->for($batch);

    expect([$summary->count, $summary->totalCents])->toBe([2, 25_000])
        ->and([$summary->countDifference, $summary->totalDifferenceCents])->toBe([-1, -20_000])
        ->and([$summary->hasControlTotals, $summary->isBalanced, $summary->hasVariance])->toBe([true, false, true]);
});

it('is balanced when the count and the total meet the control totals', function () {
    $batch = GiftBatch::factory()->expecting(2, 25_000)->create();
    recordGift(Constituent::factory()->create(), 10_000, batch: $batch);
    recordGift(Constituent::factory()->create(), 15_000, batch: $batch);

    $summary = app(GiftBatchSummaryService::class)->for($batch);

    expect([$summary->countDifference, $summary->totalDifferenceCents])->toBe([0, 0])
        ->and([$summary->isBalanced, $summary->hasVariance])->toBe([true, false]);
});

it('reports more entered than expected as a positive difference', function () {
    $batch = GiftBatch::factory()->expecting(1, 10_000)->create();
    recordGift(Constituent::factory()->create(), 10_000, batch: $batch);
    recordGift(Constituent::factory()->create(), 2_500, batch: $batch);

    $summary = app(GiftBatchSummaryService::class)->for($batch);

    expect([$summary->countDifference, $summary->totalDifferenceCents])->toBe([1, 2_500]);
});

it('has neither a balance nor a variance without control totals', function () {
    $batch = GiftBatch::factory()->create();
    recordGift(Constituent::factory()->create(), 10_000, batch: $batch);

    $summary = app(GiftBatchSummaryService::class)->for($batch);

    expect([$summary->countDifference, $summary->totalDifferenceCents])->toBe([null, null])
        ->and([$summary->hasControlTotals, $summary->isBalanced, $summary->hasVariance])->toBe([false, false, false]);
});

it('checks only the control total that was set', function () {
    $batch = GiftBatch::factory()->create(['expected_total_cents' => 10_000]);
    recordGift(Constituent::factory()->create(), 6_000, batch: $batch);
    recordGift(Constituent::factory()->create(), 4_000, batch: $batch);

    $summary = app(GiftBatchSummaryService::class)->for($batch);

    expect([$summary->countDifference, $summary->totalDifferenceCents, $summary->isBalanced])->toBe([null, 0, true]);
});

it('breaks the batch down by fund, largest first, counting a split gift once per fund', function () {
    $batch = GiftBatch::factory()->create();
    $general = Fund::factory()->create(['name' => 'General Fund']);
    $building = Fund::factory()->create(['name' => 'Building Fund']);
    recordGift(Constituent::factory()->create(), 10_000, batch: $batch, designations: [new DesignationData($general)]);
    recordGift(Constituent::factory()->create(), 30_000, batch: $batch, designations: [
        new DesignationData($building, 25_000),
        new DesignationData($general, 5_000),
    ]);

    $funds = app(GiftBatchSummaryService::class)->for($batch)->funds;

    expect(array_map(fn (FundSubtotal $fund): array => [$fund->fundName, $fund->giftCount, $fund->totalCents], $funds))->toBe([
        ['Building Fund', 1, 25_000],
        ['General Fund', 2, 15_000],
    ]);
});

it('names the gifts that repeat a donor and a check number within the batch', function () {
    $batch = GiftBatch::factory()->create();
    $ada = Constituent::factory()->create();
    $first = recordGift($ada, 10_000, batch: $batch, checkNumber: '1042');
    $second = recordGift($ada, 10_000, batch: $batch, checkNumber: '1042');
    recordGift($ada, 5_000, batch: $batch, checkNumber: '1043');
    recordGift(Constituent::factory()->create(), 10_000, batch: $batch, checkNumber: '1042');
    recordGift($ada, 10_000, checkNumber: '1042');

    $summary = app(GiftBatchSummaryService::class)->for($batch);

    expect($summary->duplicateGiftIds)->toBe([$first->id, $second->id]);
});

it('summarizes an empty batch as nothing entered', function () {
    $batch = GiftBatch::factory()->expecting(2, 5_000)->create();

    $summary = app(GiftBatchSummaryService::class)->for($batch);

    expect([$summary->count, $summary->totalCents, $summary->funds, $summary->duplicateGiftIds, $summary->lastSavedAt])
        ->toBe([0, 0, [], [], null]);
});
