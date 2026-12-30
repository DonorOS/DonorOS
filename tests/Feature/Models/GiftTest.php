<?php

declare(strict_types=1);

use App\Actions\Gifts\ReverseGiftAction;
use App\Enums\GiftStatus;
use App\Enums\LedgerStatus;
use App\Enums\ReversalReason;
use App\Models\Constituent;
use App\Models\Gift;
use App\Models\Receipt;

it('separates posted gifts from drafts', function () {
    $draft = Gift::factory()->create();
    $posted = Gift::factory()->posted()->create();

    expect(Gift::query()->posted()->pluck('id')->all())->toBe([$posted->id])
        ->and(Gift::query()->draft()->pluck('id')->all())->toBe([$draft->id]);
});

it('starts as a draft', function () {
    $gift = Gift::factory()->create()->refresh();

    expect($gift->status)->toBe(GiftStatus::Draft)
        ->and($gift->isPosted())->toBeFalse()
        ->and($gift->posted_at)->toBeNull();
});

it('does not accept its posted state through mass assignment', function () {
    $gift = Gift::factory()->create();

    $gift->fill(['status' => GiftStatus::Posted, 'posted_at' => now(), 'posted_by' => 1]);

    expect($gift->status)->toBe(GiftStatus::Draft)
        ->and($gift->posted_at)->toBeNull()
        ->and($gift->posted_by)->toBeNull();
});

it('stores the gift date as a date with no time', function () {
    $gift = Gift::factory()->create(['gift_date' => '2026-03-15 21:45:00']);

    $this->assertDatabaseHas('gifts', ['id' => $gift->id, 'gift_date' => '2026-03-15']);
    expect($gift->refresh()->gift_date->format('Y-m-d H:i:s'))->toBe('2026-03-15 00:00:00');
});

it('finds gifts by date on the last day of a period', function () {
    $gift = Gift::factory()->create(['gift_date' => '2026-12-31']);

    $found = Gift::query()->where('gift_date', '<=', '2026-12-31')->pluck('id')->all();

    expect($found)->toBe([$gift->id]);
});

it('reads where an entry stands from the reversals recorded against it', function () {
    $donor = Constituent::factory()->create();
    $draft = recordGift($donor, 10_000, asDraft: true);
    $posted = recordGift($donor, 10_000);
    $partlyReversed = recordGift($donor, 10_000);
    $reversed = recordGift($donor, 10_000);
    $partial = app(ReverseGiftAction::class)->handle($partlyReversed, ReversalReason::Refund, amountCents: 4_000);
    app(ReverseGiftAction::class)->handle($reversed, ReversalReason::Refund);

    expect($draft->ledgerStatus())->toBe(LedgerStatus::Draft)
        ->and($posted->ledgerStatus())->toBe(LedgerStatus::Posted)
        ->and($partlyReversed->ledgerStatus())->toBe(LedgerStatus::PartlyReversed)
        ->and($reversed->ledgerStatus())->toBe(LedgerStatus::Reversed)
        ->and($partial->ledgerStatus())->toBe(LedgerStatus::Reversal)
        ->and([$partlyReversed->reversedCents(), $partlyReversed->standingCents()])->toBe([4_000, 6_000])
        ->and([$reversed->reversedCents(), $reversed->standingCents()])->toBe([10_000, 0]);
});

it('reads the same standing from a loaded total as from a query', function () {
    $gift = recordGift(Constituent::factory()->create(), 10_000);
    app(ReverseGiftAction::class)->handle($gift, ReversalReason::Refund, amountCents: 2_500);
    app(ReverseGiftAction::class)->handle($gift, ReversalReason::Refund, amountCents: 1_500);

    $loaded = Gift::query()->withReversedCents()->whereKey($gift->id)->sole();

    expect($loaded->getAttribute('reversed_cents'))->toEqual(-4_000)
        ->and($loaded->standingCents())->toBe(6_000)
        ->and($loaded->ledgerStatus())->toBe(LedgerStatus::PartlyReversed);
});

it('finds the gifts that still stand', function () {
    $donor = Constituent::factory()->create();
    $posted = recordGift($donor, 10_000);
    $partlyReversed = recordGift($donor, 10_000);
    recordGift($donor, 10_000, asDraft: true);
    app(ReverseGiftAction::class)->handle($partlyReversed, ReversalReason::Refund, amountCents: 9_999);
    app(ReverseGiftAction::class)->handle(recordGift($donor, 10_000), ReversalReason::Refund);

    expect(Gift::query()->standing()->orderBy('id')->pluck('id')->all())->toBe([$posted->id, $partlyReversed->id]);
});

it('finds the same standing gifts asked one donor at a time as asked across the ledger', function () {
    $donor = Constituent::factory()->create();
    $other = Constituent::factory()->create();
    $posted = recordGift($donor, 10_000);
    $partlyReversed = recordGift($donor, 10_000);
    $reversedInTwo = recordGift($donor, 10_000);
    $reversed = recordGift($donor, 10_000);
    recordGift($donor, 10_000, asDraft: true);
    $elsewhere = recordGift($other, 10_000);
    app(ReverseGiftAction::class)->handle($partlyReversed, ReversalReason::Refund, amountCents: 9_999);
    app(ReverseGiftAction::class)->handle($reversedInTwo, ReversalReason::Refund, amountCents: 4_000);
    app(ReverseGiftAction::class)->handle($reversedInTwo, ReversalReason::Refund, amountCents: 6_000);
    app(ReverseGiftAction::class)->handle($reversed, ReversalReason::Refund);

    $standing = [$posted->id, $partlyReversed->id, $elsewhere->id];

    expect(Gift::query()->standingForOneDonor()->orderBy('id')->pluck('id')->all())->toBe($standing)
        ->and(Gift::query()->standing()->orderBy('id')->pluck('id')->all())->toBe($standing)
        ->and(Gift::query()->standingForOneDonor()->where('donor_id', $donor->id)->orderBy('id')->pluck('id')->all())
        ->toBe([$posted->id, $partlyReversed->id]);
});

it('counts a gift that was acknowledged before it was imported as acknowledged, with no receipt', function () {
    $donor = Constituent::factory()->create();
    $imported = recordGift($donor, 10_000, acknowledgedElsewhere: true);
    $waiting = recordGift($donor, 10_000);

    expect(Gift::query()->unacknowledged()->pluck('id')->all())->toBe([$waiting->id])
        ->and(Gift::query()->acknowledged()->pluck('id')->all())->toBe([$imported->id])
        ->and($imported->receiptInForce())->toBeNull();
});

it('counts a gift as acknowledged only while a receipt for it is in force', function () {
    $donor = Constituent::factory()->create();
    $waiting = recordGift($donor, 10_000);
    $receipted = recordGift($donor, 10_000);
    $voided = recordGift($donor, 10_000);
    $reissued = recordGift($donor, 10_000);
    $receipt = acknowledge($receipted);
    Receipt::factory()->voided()->create(['constituent_id' => $donor->id])->gifts()->attach([$voided->id, $reissued->id]);
    $replacement = acknowledge($reissued);

    expect(Gift::query()->unacknowledged()->orderBy('id')->pluck('id')->all())->toBe([$waiting->id, $voided->id])
        ->and(Gift::query()->acknowledged()->orderBy('id')->pluck('id')->all())->toBe([$receipted->id, $reissued->id])
        ->and($receipted->receiptInForce()?->id)->toBe($receipt->id)
        ->and($reissued->receiptInForce()?->id)->toBe($replacement->id)
        ->and($voided->receiptInForce())->toBeNull()
        ->and($waiting->receiptInForce())->toBeNull();
});
