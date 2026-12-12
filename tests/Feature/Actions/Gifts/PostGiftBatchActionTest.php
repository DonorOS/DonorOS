<?php

declare(strict_types=1);

use App\Actions\Gifts\CloseGiftBatchAction;
use App\Actions\Gifts\Data\DesignationData;
use App\Actions\Gifts\PostGiftBatchAction;
use App\Enums\GiftBatchStatus;
use App\Enums\GiftStatus;
use App\Exceptions\InvariantViolationException;
use App\Models\Constituent;
use App\Models\Fund;
use App\Models\GiftBatch;
use App\Models\User;
use App\Services\Giving\Data\Period;
use App\Services\Giving\RevenueService;

it('posts every gift in a batch that matches its tally sheet', function () {
    $this->freezeTime();
    $staff = User::factory()->create();
    $batch = GiftBatch::factory()->expecting(3, 45_000)->create();
    recordGift(Constituent::factory()->create(), 10_000, batch: $batch);
    recordGift(Constituent::factory()->create(), 15_000, batch: $batch);
    recordGift(Constituent::factory()->create(), 20_000, batch: $batch);

    $posted = app(PostGiftBatchAction::class)->handle($batch, $staff);

    expect($posted->status)->toBe(GiftBatchStatus::Posted);
    $this->assertDatabaseHas('gift_batches', [
        'id' => $batch->id,
        'status' => GiftBatchStatus::Posted,
        'posted_at' => now(),
        'posted_by' => $staff->id,
    ]);
    $this->assertDatabaseMissing('gifts', ['batch_id' => $batch->id, 'status' => GiftStatus::Draft]);
    $this->assertDatabaseHas('gifts', ['batch_id' => $batch->id, 'amount_cents' => 20_000, 'posted_by' => $staff->id, 'posted_at' => now()]);
    expect(app(RevenueService::class)->total(Period::allTime())->all())->toBe(['USD' => 45_000]);
});

it('keeps batched gifts out of revenue until the batch is posted', function () {
    $batch = GiftBatch::factory()->create();
    recordGift(Constituent::factory()->create(), 10_000, batch: $batch);

    $revenue = app(RevenueService::class)->total(Period::allTime());

    expect($revenue->all())->toBe([]);
});

it('posts a batch that was closed first', function () {
    $batch = GiftBatch::factory()->expecting(1, 10_000)->create();
    recordGift(Constituent::factory()->create(), 10_000, batch: $batch);
    $closed = app(CloseGiftBatchAction::class)->handle($batch);

    $posted = app(PostGiftBatchAction::class)->handle($closed);

    expect($posted->status)->toBe(GiftBatchStatus::Posted);
    $this->assertDatabaseHas('gifts', ['batch_id' => $batch->id, 'status' => GiftStatus::Posted]);
});

it('refuses to post a batch that does not match its tally sheet', function (int $expectedCount, int $expectedTotalCents, string $message) {
    $batch = GiftBatch::factory()->expecting($expectedCount, $expectedTotalCents)->create();
    recordGift(Constituent::factory()->create(), 10_000, batch: $batch);
    recordGift(Constituent::factory()->create(), 5_000, batch: $batch);

    $post = fn () => app(PostGiftBatchAction::class)->handle($batch);

    expect($post)->toThrow(InvariantViolationException::class, "Batch {$batch->id} is out of balance: {$message}");
    $this->assertDatabaseHas('gift_batches', ['id' => $batch->id, 'status' => GiftBatchStatus::Open, 'posted_at' => null]);
    $this->assertDatabaseMissing('gifts', ['batch_id' => $batch->id, 'status' => GiftStatus::Posted]);
})->with([
    'a gift is missing' => [3, 15_000, 'it holds 2 gifts but 3 were expected.'],
    'an extra gift' => [1, 15_000, 'it holds 2 gifts but 1 were expected.'],
    'the total is off' => [2, 15_001, 'its gifts total 150.00 USD but 150.01 USD was expected.'],
]);

it('posts none of the batch when one gift is not fully designated', function () {
    $batch = GiftBatch::factory()->expecting(2, 30_000)->create();
    recordGift(Constituent::factory()->create(), 10_000, batch: $batch);
    $unbalanced = recordGift(Constituent::factory()->create(), 20_000, batch: $batch, designations: [
        new DesignationData(Fund::factory()->create(), 15_000),
    ]);

    $post = fn () => app(PostGiftBatchAction::class)->handle($batch);

    expect($post)->toThrow(
        InvariantViolationException::class,
        "Gift {$unbalanced->id} cannot be posted: its designations total 150.00 USD but the gift amount is 200.00 USD.",
    );
    $this->assertDatabaseHas('gift_batches', ['id' => $batch->id, 'status' => GiftBatchStatus::Open, 'posted_at' => null]);
    $this->assertDatabaseMissing('gifts', ['batch_id' => $batch->id, 'status' => GiftStatus::Posted]);
});

it('refuses a batch it cannot post', function (Closure $batch, string $message) {
    $batch = $batch();

    $post = fn () => app(PostGiftBatchAction::class)->handle($batch);

    expect($post)->toThrow(InvariantViolationException::class, "Batch {$batch->id} {$message}");
})->with([
    'already posted' => [fn () => GiftBatch::factory()->posted()->create(), 'is already posted.'],
    'empty' => [fn () => GiftBatch::factory()->create(), 'has no gifts.'],
]);

it('posts a batch that differs from its control totals once the difference is accepted', function () {
    $batch = GiftBatch::factory()->expecting(3, 45_000)->create();
    recordGift(Constituent::factory()->create(), 10_000, batch: $batch);
    recordGift(Constituent::factory()->create(), 15_000, batch: $batch);

    $posted = app(PostGiftBatchAction::class)->handle($batch, acceptVariance: true);

    expect($posted->status)->toBe(GiftBatchStatus::Posted);
    $this->assertDatabaseHas('gift_batches', ['id' => $batch->id, 'expected_count' => 3, 'expected_total_cents' => 45_000]);
    $this->assertDatabaseMissing('gifts', ['batch_id' => $batch->id, 'status' => GiftStatus::Draft]);
    expect(app(RevenueService::class)->total(Period::allTime())->all())->toBe(['USD' => 25_000]);
});

it('refuses to post an empty batch even when a difference is accepted', function () {
    $batch = GiftBatch::factory()->expecting(1, 10_000)->create();

    $post = fn () => app(PostGiftBatchAction::class)->handle($batch, acceptVariance: true);

    expect($post)->toThrow(InvariantViolationException::class, "Batch {$batch->id} has no gifts.");
    $this->assertDatabaseHas('gift_batches', ['id' => $batch->id, 'status' => GiftBatchStatus::Open]);
});
