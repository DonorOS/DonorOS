<?php

declare(strict_types=1);

use App\Actions\Gifts\PostGiftAction;
use App\Enums\GiftStatus;
use App\Enums\PledgeStatus;
use App\Exceptions\InvariantViolationException;
use App\Models\Fund;
use App\Models\Gift;
use App\Models\GiftBatch;
use App\Models\GiftDesignation;
use App\Models\Pledge;
use App\Models\User;

it('posts a draft whose designations total its amount', function () {
    $this->freezeTime();
    $staff = User::factory()->create();
    $gift = Gift::factory()->designatedTo(Fund::factory()->create())->create(['amount_cents' => 10_000]);

    $posted = app(PostGiftAction::class)->handle($gift, $staff);

    expect($posted->isPosted())->toBeTrue();
    $this->assertDatabaseHas('gifts', [
        'id' => $gift->id,
        'status' => GiftStatus::Posted,
        'posted_at' => now(),
        'posted_by' => $staff->id,
    ]);
});

it('refuses a draft whose designations do not total its amount', function (array $amounts, string $message) {
    $gift = Gift::factory()->create(['amount_cents' => 10_000]);
    foreach ($amounts as $amountCents) {
        GiftDesignation::factory()->create(['gift_id' => $gift->id, 'amount_cents' => $amountCents]);
    }

    $post = fn () => app(PostGiftAction::class)->handle($gift);

    expect($post)->toThrow(
        InvariantViolationException::class,
        "Gift {$gift->id} cannot be posted: its designations total {$message} but the gift amount is 100.00 USD.",
    );
    $this->assertDatabaseHas('gifts', ['id' => $gift->id, 'status' => GiftStatus::Draft, 'posted_at' => null]);
})->with([
    'one cent short' => [[9_999], '99.99 USD'],
    'one cent over' => [[6_000, 4_001], '100.01 USD'],
    'no designations' => [[], '0.00 USD'],
    'the right total with a negative part' => [[15_000, -5_000], '100.00 USD'],
]);

it('refuses a gift that is already posted', function () {
    $gift = Gift::factory()->posted()->create();

    $post = fn () => app(PostGiftAction::class)->handle($gift);

    expect($post)->toThrow(InvariantViolationException::class, "Gift {$gift->id} is already posted.");
});

it('refuses to post a batched gift apart from its batch', function () {
    $batch = GiftBatch::factory()->create();
    $gift = Gift::factory()->designatedTo(Fund::factory()->create())->create(['batch_id' => $batch->id]);

    $post = fn () => app(PostGiftAction::class)->handle($gift);

    expect($post)->toThrow(InvariantViolationException::class, "Gift {$gift->id} belongs to batch {$batch->id} and is posted with it.");
    $this->assertDatabaseHas('gifts', ['id' => $gift->id, 'status' => GiftStatus::Draft]);
});

it('marks a pledge fulfilled when the gift that completes it is posted', function () {
    $pledge = Pledge::factory()->create(['total_cents' => 10_000]);
    $gift = Gift::factory()->designatedTo(Fund::factory()->create())->create([
        'donor_id' => $pledge->constituent_id,
        'amount_cents' => 10_000,
        'pledge_id' => $pledge->id,
    ]);

    app(PostGiftAction::class)->handle($gift);

    $this->assertDatabaseHas('pledges', ['id' => $pledge->id, 'status' => PledgeStatus::Fulfilled]);
});
