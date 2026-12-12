<?php

declare(strict_types=1);

use App\Actions\Gifts\CloseGiftBatchAction;
use App\Enums\GiftBatchStatus;
use App\Enums\GiftStatus;
use App\Exceptions\InvariantViolationException;
use App\Models\Constituent;
use App\Models\GiftBatch;
use App\Models\User;

it('closes an open batch that matches its tally sheet', function () {
    $this->freezeTime();
    $staff = User::factory()->create();
    $batch = GiftBatch::factory()->expecting(2, 30_000)->create();
    recordGift(Constituent::factory()->create(), 10_000, batch: $batch);
    recordGift(Constituent::factory()->create(), 20_000, batch: $batch);

    $closed = app(CloseGiftBatchAction::class)->handle($batch, $staff);

    expect($closed->status)->toBe(GiftBatchStatus::Closed);
    $this->assertDatabaseHas('gift_batches', [
        'id' => $batch->id,
        'status' => GiftBatchStatus::Closed,
        'closed_at' => now(),
        'closed_by' => $staff->id,
        'posted_at' => null,
    ]);
    $this->assertDatabaseMissing('gifts', ['batch_id' => $batch->id, 'status' => GiftStatus::Posted]);
});

it('refuses to close a batch that does not match its tally sheet', function (int $expectedCount, int $expectedTotalCents, string $message) {
    $batch = GiftBatch::factory()->expecting($expectedCount, $expectedTotalCents)->create();
    recordGift(Constituent::factory()->create(), 10_000, batch: $batch);
    recordGift(Constituent::factory()->create(), 5_000, batch: $batch);

    $close = fn () => app(CloseGiftBatchAction::class)->handle($batch);

    expect($close)->toThrow(InvariantViolationException::class, "Batch {$batch->id} is out of balance: {$message}");
    $this->assertDatabaseHas('gift_batches', ['id' => $batch->id, 'status' => GiftBatchStatus::Open]);
})->with([
    'a gift is missing' => [3, 15_000, 'it holds 2 gifts but 3 were expected.'],
    'the total is off' => [2, 20_000, 'its gifts total 150.00 USD but 200.00 USD was expected.'],
]);

it('does not check a tally that was left blank', function () {
    $batch = GiftBatch::factory()->create();
    recordGift(Constituent::factory()->create(), 10_000, batch: $batch);

    $closed = app(CloseGiftBatchAction::class)->handle($batch);

    expect($closed->status)->toBe(GiftBatchStatus::Closed);
});

it('refuses to close a batch with no gifts', function () {
    $batch = GiftBatch::factory()->create();

    $close = fn () => app(CloseGiftBatchAction::class)->handle($batch);

    expect($close)->toThrow(InvariantViolationException::class, "Batch {$batch->id} has no gifts.");
});

it('refuses to close a batch that is not open', function (string $state) {
    $batch = GiftBatch::factory()->{$state}()->create();

    $close = fn () => app(CloseGiftBatchAction::class)->handle($batch);

    expect($close)->toThrow(InvariantViolationException::class, "Batch {$batch->id} is not open.");
})->with([
    'already closed' => ['closed'],
    'already posted' => ['posted'],
]);
