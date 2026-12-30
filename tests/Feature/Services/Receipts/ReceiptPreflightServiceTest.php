<?php

declare(strict_types=1);

use App\Actions\Gifts\PostGiftBatchAction;
use App\Actions\Gifts\ReverseGiftAction;
use App\Enums\ReceiptChannel;
use App\Enums\ReversalReason;
use App\Models\Address;
use App\Models\Constituent;
use App\Models\EmailAddress;
use App\Models\GiftBatch;
use App\Models\Receipt;
use App\Services\Receipts\Data\ReceiptPreflight;
use App\Services\Receipts\Data\ReceiptRecipient;
use App\Services\Receipts\ReceiptPreflightService;
use Tests\Fixtures\SampleLedger;

/**
 * A donor by first name, reached the way the test says.
 *
 * @param  array<string, mixed>  $consent
 */
function donorNamed(string $firstName, ?string $email = null, bool $hasAddress = false, array $consent = []): Constituent
{
    $donor = Constituent::factory()->create(['first_name' => $firstName, 'last_name' => 'Reyes', ...$consent]);

    if ($email !== null) {
        EmailAddress::factory()->primary()->create(['constituent_id' => $donor->id, 'email' => $email]);
    }

    if ($hasAddress) {
        Address::factory()->primary()->create(['household_id' => $donor->household_id]);
    }

    return $donor;
}

/**
 * The recipients of a pre-flight as name => channel.
 *
 * @return array<string, string>
 */
function channelsOf(ReceiptPreflight $preflight): array
{
    return collect($preflight->recipients)
        ->mapWithKeys(fn (ReceiptRecipient $recipient): array => [$recipient->name => $recipient->plan->channel->value])
        ->all();
}

it('sorts the unacknowledged gifts by how each receipt can go out', function () {
    emailIsSetUp();
    recordGift(donorNamed('Ana', 'ana@example.org'), 10_000, giftDate: '2026-03-01');
    recordGift(donorNamed('Ben', 'ben@example.org', hasAddress: true, consent: ['do_not_email' => true]), 10_000, giftDate: '2026-03-02');
    recordGift(donorNamed('Cal', hasAddress: true), 10_000, giftDate: '2026-03-03');
    recordGift(donorNamed('Dee'), 10_000, giftDate: '2026-03-04');
    recordGift(donorNamed('Eve', hasAddress: true, consent: ['do_not_mail' => true]), 10_000, giftDate: '2026-03-05');

    $preflight = app(ReceiptPreflightService::class)->forUnacknowledged();

    expect(channelsOf($preflight))->toBe([
        'Ana Reyes' => 'email',
        'Ben Reyes' => 'print',
        'Cal Reyes' => 'print',
        'Dee Reyes' => 'missing_address',
        'Eve Reyes' => 'not_permitted',
    ])
        ->and($preflight->count(ReceiptChannel::Email))->toBe(1)
        ->and($preflight->count(ReceiptChannel::Print))->toBe(2)
        ->and($preflight->count(ReceiptChannel::MissingAddress))->toBe(1)
        ->and($preflight->count(ReceiptChannel::NotPermitted))->toBe(1)
        ->and($preflight->sendable())->toBe(3);
});

it('leaves out gifts that are receipted, still drafts, or reversed in full', function () {
    $waiting = recordGift(donorNamed('Ana', 'ana@example.org'), 10_000);
    acknowledge(recordGift(donorNamed('Ben', 'ben@example.org'), 10_000));
    recordGift(donorNamed('Cal', 'cal@example.org'), 10_000, batch: GiftBatch::factory()->create());
    app(ReverseGiftAction::class)->handle(recordGift(donorNamed('Dee', 'dee@example.org'), 10_000), ReversalReason::EntryError);

    $preflight = app(ReceiptPreflightService::class)->forUnacknowledged();

    expect(array_map(fn (ReceiptRecipient $recipient): ?int => $recipient->giftId, $preflight->recipients))->toBe([$waiting->id]);
});

it('covers only the gifts of the batch it is asked about', function () {
    $batch = GiftBatch::factory()->create();
    $inBatch = recordGift(donorNamed('Ana', 'ana@example.org'), 10_000, batch: $batch);
    app(PostGiftBatchAction::class)->handle($batch);
    recordGift(donorNamed('Ben', 'ben@example.org'), 10_000);

    $preflight = app(ReceiptPreflightService::class)->forBatch($batch);

    expect(array_map(fn (ReceiptRecipient $recipient): ?int => $recipient->giftId, $preflight->recipients))->toBe([$inBatch->id]);
});

it('plans one joint statement for a household and one for everyone else who gave in the year', function () {
    $ledger = SampleLedger::create();
    recordGift($ledger->sam, 5_000, giftDate: '2025-12-31');

    $preflight = app(ReceiptPreflightService::class)->forYear(2026);

    expect(collect($preflight->recipients)->map(fn (ReceiptRecipient $recipient): array => [
        $recipient->name, $recipient->householdId, $recipient->constituentId,
    ])->all())->toBe([
        ['Lakeshore Charitable Fund', null, $ledger->dafSponsor->id],
        ['Morales Household', $ledger->household->id, null],
        ['Northfield Manufacturing', null, $ledger->employer->id],
        ['Sam Okafor', null, $ledger->sam->id],
    ])->and($preflight->alreadyIssued)->toBe(0);
});

it('plans no statement for a year in which a donor has no standing gift', function () {
    $ledger = SampleLedger::create();

    expect(app(ReceiptPreflightService::class)->forYear(2025)->recipients)->toBe([]);
});

it('leaves out a recipient whose statement for the year is already in force', function () {
    $ledger = SampleLedger::create();
    Receipt::factory()->annualStatement(2026)->forHousehold($ledger->household)->create();
    Receipt::factory()->annualStatement(2026)->voided()->create(['constituent_id' => $ledger->sam->id]);
    Receipt::factory()->annualStatement(2025)->create(['constituent_id' => $ledger->employer->id]);

    $preflight = app(ReceiptPreflightService::class)->forYear(2026);

    expect(array_keys(channelsOf($preflight)))->toBe(['Lakeshore Charitable Fund', 'Northfield Manufacturing', 'Sam Okafor'])
        ->and($preflight->alreadyIssued)->toBe(1);
});

it('gives the other member their own statement when one member already has theirs', function () {
    $ledger = SampleLedger::create();
    Receipt::factory()->annualStatement(2026)->create(['constituent_id' => $ledger->elena->id]);

    $preflight = app(ReceiptPreflightService::class)->forYear(2026);

    expect(collect($preflight->recipients)->map(fn (ReceiptRecipient $recipient): array => [
        $recipient->name, $recipient->householdId, $recipient->constituentId,
    ])->all())->toContain(['David Morales', null, $ledger->david->id])
        ->not->toContain(['Morales Household', $ledger->household->id, null])
        ->and($preflight->alreadyIssued)->toBe(1);
});

it('breaks a run down before it starts only up to a size', function () {
    $batch = GiftBatch::factory()->create();
    foreach (range(1, 3) as $day) {
        recordGift(Constituent::factory()->create(), 5_000, giftDate: "2026-03-0{$day}", batch: $day === 1 ? $batch : null);
    }
    app(PostGiftBatchAction::class)->handle($batch);

    $upToTwo = app()->make(ReceiptPreflightService::class, ['mostBrokenDown' => 2]);
    $upToThree = app()->make(ReceiptPreflightService::class, ['mostBrokenDown' => 3]);

    expect($upToTwo->previewForUnacknowledged()->isBrokenDown)->toBeFalse()
        ->and($upToTwo->previewForUnacknowledged()->recipients)->toBe([])
        ->and($upToTwo->previewForYear(2026)->isBrokenDown)->toBeFalse()
        ->and($upToTwo->previewForYear(2025)->isBrokenDown)->toBeTrue()
        ->and($upToTwo->previewForBatch($batch)->isBrokenDown)->toBeTrue()
        ->and($upToTwo->previewForBatch($batch)->recipients)->toHaveCount(1)
        ->and($upToThree->previewForUnacknowledged()->isBrokenDown)->toBeTrue()
        ->and($upToThree->previewForUnacknowledged()->recipients)->toHaveCount(3)
        ->and($upToThree->previewForYear(2026)->recipients)->toHaveCount(3)
        ->and($upToTwo->forUnacknowledged()->recipients)->toHaveCount(3);
});
