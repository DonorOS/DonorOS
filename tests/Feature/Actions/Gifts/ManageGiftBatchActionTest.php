<?php

declare(strict_types=1);

use App\Actions\Gifts\Data\GiftBatchData;
use App\Actions\Gifts\ManageGiftBatchAction;
use App\Enums\GiftBatchStatus;
use App\Enums\PaymentMethod;
use App\Exceptions\InvariantViolationException;
use App\Models\Campaign;
use App\Models\Constituent;
use App\Models\Fund;
use App\Models\GiftBatch;
use App\Models\User;

it('opens a batch as a saved record with its entry defaults and control totals', function () {
    $staff = User::factory()->create();
    $fund = Fund::factory()->create();
    $campaign = Campaign::factory()->create();

    $batch = app(ManageGiftBatchAction::class)->open(new GiftBatchData(
        name: '  Monday mail ',
        depositDate: '2026-12-14',
        defaultFund: $fund,
        defaultCampaign: $campaign,
        expectedCount: 50,
        expectedTotalCents: 1_250_000,
    ), $staff);

    $this->assertDatabaseHas('gift_batches', [
        'id' => $batch->id,
        'name' => 'Monday mail',
        'status' => GiftBatchStatus::Open,
        'currency' => 'USD',
        'deposit_date' => '2026-12-14',
        'default_payment_method' => PaymentMethod::Check,
        'default_fund_id' => $fund->id,
        'default_campaign_id' => $campaign->id,
        'expected_count' => 50,
        'expected_total_cents' => 1_250_000,
        'created_by' => $staff->id,
    ]);
});

it('dates a batch for deposit today when no date is given', function () {
    $this->travelTo('2026-12-12 10:00:00');

    $batch = app(ManageGiftBatchAction::class)->open(new GiftBatchData);

    expect($batch->refresh()->deposit_date?->toDateString())->toBe('2026-12-12')
        ->and($batch->expected_count)->toBeNull()
        ->and($batch->expected_total_cents)->toBeNull();
});

it('refuses a batch header that breaks a rule', function (GiftBatchData $data, string $message) {
    $open = fn () => app(ManageGiftBatchAction::class)->open($data);

    expect($open)->toThrow(InvariantViolationException::class, $message);
    $this->assertDatabaseCount('gift_batches', 0);
})->with([
    'a non-cash payment method' => [new GiftBatchData(defaultPaymentMethod: PaymentMethod::Stock), 'A stock or in-kind gift needs a description'],
    'a negative count' => [new GiftBatchData(expectedCount: -1), 'The expected number of gifts cannot be negative.'],
    'a negative control total' => [new GiftBatchData(expectedTotalCents: -100), 'The control total cannot be negative.'],
    'a malformed currency' => [new GiftBatchData(currency: 'usd'), 'The currency must be a three-letter ISO 4217 code in upper case.'],
]);

it('changes the header of an open batch', function () {
    $batch = GiftBatch::factory()->expecting(2, 5_000)->create(['name' => 'Mail']);
    $fund = Fund::factory()->create();

    app(ManageGiftBatchAction::class)->update($batch, new GiftBatchData(
        name: 'Gala checks',
        depositDate: '2026-11-30',
        defaultPaymentMethod: PaymentMethod::Cash,
        defaultFund: $fund,
        expectedCount: 3,
    ));

    $this->assertDatabaseHas('gift_batches', [
        'id' => $batch->id,
        'name' => 'Gala checks',
        'deposit_date' => '2026-11-30',
        'default_payment_method' => PaymentMethod::Cash,
        'default_fund_id' => $fund->id,
        'expected_count' => 3,
        'expected_total_cents' => null,
    ]);
});

it('refuses to change a batch that is no longer open', function (string $state) {
    $batch = GiftBatch::factory()->{$state}()->create(['name' => 'Mail']);

    $update = fn () => app(ManageGiftBatchAction::class)->update($batch, new GiftBatchData(name: 'Renamed'));

    expect($update)->toThrow(InvariantViolationException::class, "Batch {$batch->id} is not open, so it cannot be changed.");
    $this->assertDatabaseHas('gift_batches', ['id' => $batch->id, 'name' => 'Mail']);
})->with(['closed', 'posted']);

it('reopens a closed batch', function () {
    $batch = GiftBatch::factory()->closed()->create();

    app(ManageGiftBatchAction::class)->reopen($batch);

    $this->assertDatabaseHas('gift_batches', ['id' => $batch->id, 'status' => GiftBatchStatus::Open, 'closed_at' => null]);
});

it('refuses to reopen a posted batch', function () {
    $batch = GiftBatch::factory()->posted()->create();

    $reopen = fn () => app(ManageGiftBatchAction::class)->reopen($batch);

    expect($reopen)->toThrow(InvariantViolationException::class, "Batch {$batch->id} is not closed.");
    $this->assertDatabaseHas('gift_batches', ['id' => $batch->id, 'status' => GiftBatchStatus::Posted]);
});

it('discards an open batch that holds no gifts', function () {
    $batch = GiftBatch::factory()->create();

    app(ManageGiftBatchAction::class)->discard($batch);

    $this->assertModelMissing($batch);
});

it('refuses to discard a batch that holds gifts', function () {
    $batch = GiftBatch::factory()->create();
    recordGift(Constituent::factory()->create(), 10_000, batch: $batch);

    $discard = fn () => app(ManageGiftBatchAction::class)->discard($batch);

    expect($discard)->toThrow(InvariantViolationException::class, 'Remove the gifts in the batch before discarding it.');
    $this->assertModelExists($batch);
});
