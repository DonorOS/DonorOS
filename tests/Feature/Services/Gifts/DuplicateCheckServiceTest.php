<?php

declare(strict_types=1);

use App\Actions\Gifts\ReverseGiftAction;
use App\Enums\ReversalReason;
use App\Models\Constituent;
use App\Models\GiftBatch;
use App\Services\Gifts\DuplicateCheckService;

beforeEach(function () {
    $this->travelTo('2026-12-12 10:00:00');
});

it('finds the same donor and check number in the same batch', function () {
    $batch = GiftBatch::factory()->create();
    $ada = Constituent::factory()->create();
    $earlier = recordGift($ada, 12_500, batch: $batch, checkNumber: '1042', giftDate: '2026-12-10');

    $duplicate = app(DuplicateCheckService::class)->find($ada->id, ' 1042 ', $batch);

    expect($duplicate)->not->toBeNull()
        ->and([$duplicate->giftId, $duplicate->checkNumber, $duplicate->amountCents, $duplicate->inSameBatch])->toBe([$earlier->id, '1042', 12_500, true])
        ->and($duplicate->giftDate->toDateString())->toBe('2026-12-10');
});

it('finds the check on a gift recorded in the past year outside the batch', function () {
    $ada = Constituent::factory()->create();
    $posted = recordGift($ada, 5_000, checkNumber: '1042', giftDate: '2026-03-15');

    $duplicate = app(DuplicateCheckService::class)->find($ada->id, '1042', GiftBatch::factory()->create());

    expect([$duplicate?->giftId, $duplicate?->inSameBatch])->toBe([$posted->id, false]);
});

it('finds nothing for a check that is not a repeat', function (Closure $earlier, ?string $checkNumber) {
    $ada = Constituent::factory()->create();
    $earlier($ada);

    $duplicate = app(DuplicateCheckService::class)->find($ada->id, $checkNumber, GiftBatch::factory()->create());

    expect($duplicate)->toBeNull();
})->with([
    'another check number' => [fn (Constituent $ada) => recordGift($ada, 5_000, checkNumber: '1041'), '1042'],
    'the same number from another donor' => [fn (Constituent $ada) => recordGift(Constituent::factory()->create(), 5_000, checkNumber: '1042'), '1042'],
    'a check dated more than a year ago' => [fn (Constituent $ada) => recordGift($ada, 5_000, checkNumber: '1042', giftDate: '2025-12-01'), '1042'],
    'no check number typed' => [fn (Constituent $ada) => recordGift($ada, 5_000, checkNumber: '1042'), ''],
    'no check number at all' => [fn (Constituent $ada) => recordGift($ada, 5_000, checkNumber: '1042'), null],
]);

it('does not count the gift being edited as its own duplicate', function () {
    $batch = GiftBatch::factory()->create();
    $ada = Constituent::factory()->create();
    $gift = recordGift($ada, 12_500, batch: $batch, checkNumber: '1042');

    $duplicate = app(DuplicateCheckService::class)->find($ada->id, '1042', $batch, exceptGiftId: $gift->id);

    expect($duplicate)->toBeNull();
});

it('matches the original gift and not the entry that reversed it', function () {
    $ada = Constituent::factory()->create();
    $gift = recordGift($ada, 5_000, checkNumber: '1042', giftDate: '2026-11-01');
    app(ReverseGiftAction::class)->handle($gift, ReversalReason::ReturnedPayment);

    $duplicate = app(DuplicateCheckService::class)->find($ada->id, '1042');

    expect($duplicate?->giftId)->toBe($gift->id);
});
