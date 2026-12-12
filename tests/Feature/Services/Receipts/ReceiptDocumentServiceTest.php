<?php

declare(strict_types=1);

use App\Actions\Gifts\Data\SoftCreditData;
use App\Actions\Gifts\ReverseGiftAction;
use App\Enums\PaymentMethod;
use App\Enums\ReceiptType;
use App\Enums\ReversalReason;
use App\Enums\SoftCreditType;
use App\Exceptions\InvariantViolationException;
use App\Models\Address;
use App\Models\Constituent;
use App\Models\EmailAddress;
use App\Models\Gift;
use App\Services\Receipts\ReceiptDocumentService;
use Tests\Fixtures\SampleLedger;

it('states an annual statement from the donor\'s own gifts', function () {
    $ledger = SampleLedger::create();

    $statement = app(ReceiptDocumentService::class)->forConstituentYear($ledger->elena, 2026);

    expect($statement->type)->toBe(ReceiptType::AnnualStatement)
        ->and($statement->constituentId)->toBe($ledger->elena->id)
        ->and($statement->householdId)->toBeNull()
        ->and($statement->recipientName)->toBe('Elena Morales')
        ->and($statement->periodStart)->toBe('2026-01-01')
        ->and($statement->periodEnd)->toBe('2026-12-31')
        ->and($statement->totalAmountCents)->toBe(105_000)
        ->and($statement->totalTaxDeductibleCents)->toBe(105_000)
        ->and($statement->giftIds)->toBe([$ledger->pledgePayment->id, $ledger->corrected->id]);
});

it('states only the deductible part of a gift that came with a benefit', function () {
    $ledger = SampleLedger::create();

    $statement = app(ReceiptDocumentService::class)->forConstituentYear($ledger->david, 2026);

    expect($statement->totalAmountCents)->toBe(40_000)
        ->and($statement->totalTaxDeductibleCents)->toBe(32_000)
        ->and($statement->giftIds)->toBe([$ledger->galaTicket->id, $ledger->cardGift->id]);
});

it('never receipts a person for a gift they are only soft-credited on', function () {
    $advisor = Constituent::factory()->create();
    $sponsor = Constituent::factory()->organization()->create();
    recordGift($sponsor, 500_000, paymentMethod: PaymentMethod::Daf, softCredits: [
        new SoftCreditData($advisor, SoftCreditType::DafAdvisor),
    ]);

    $documents = app(ReceiptDocumentService::class);
    $advisorStatement = $documents->forConstituentYear($advisor, 2026);
    $householdStatement = $documents->forHouseholdYear($advisor->household, 2026);

    expect($advisorStatement->lines)->toBe([])
        ->and($advisorStatement->totalTaxDeductibleCents)->toBe(0)
        ->and($householdStatement->lines)->toBe([])
        ->and($householdStatement->totalTaxDeductibleCents)->toBe(0);
});

it('states a joint statement from the gifts of every household member', function () {
    $ledger = SampleLedger::create();

    $statement = app(ReceiptDocumentService::class)->forHouseholdYear($ledger->household, 2026);

    expect($statement->householdId)->toBe($ledger->household->id)
        ->and($statement->constituentId)->toBeNull()
        ->and($statement->recipientName)->toBe('Elena and David Morales')
        ->and($statement->totalAmountCents)->toBe(145_000)
        ->and($statement->totalTaxDeductibleCents)->toBe(137_000)
        ->and(array_map(fn ($line) => [$line->donorName, $line->giftDate, $line->amountCents, $line->taxDeductibleCents], $statement->lines))->toBe([
            ['Elena Morales', '2026-03-01', 100_000, 100_000],
            ['David Morales', '2026-04-10', 25_000, 17_000],
            ['Elena Morales', '2026-06-01', 5_000, 5_000],
            ['David Morales', '2026-07-04', 15_000, 15_000],
        ]);
});

it('states nothing deductible for a gift recorded as not deductible', function () {
    $donor = Constituent::factory()->create();
    recordGift($donor, 500_000, taxDeductibleCents: 0, memo: 'Qualified charitable distribution');
    recordGift($donor, 10_000);

    $statement = app(ReceiptDocumentService::class)->forConstituentYear($donor, 2026);

    expect($statement->totalAmountCents)->toBe(510_000)
        ->and($statement->totalTaxDeductibleCents)->toBe(10_000);
});

it('describes a non-cash gift and leaves its value out of the totals', function () {
    $donor = Constituent::factory()->create();
    recordGift($donor, 1_250_000, paymentMethod: PaymentMethod::Stock, assetDescription: '50 shares of Northfield common stock');
    recordGift($donor, 10_000);

    $statement = app(ReceiptDocumentService::class)->forConstituentYear($donor, 2026);
    $stock = collect($statement->lines)->firstWhere('isNonCash', true);

    expect($statement->totalAmountCents)->toBe(10_000)
        ->and($statement->totalTaxDeductibleCents)->toBe(10_000)
        ->and($stock->toArray())->toMatchArray([
            'payment_method' => 'stock',
            'amount_cents' => null,
            'tax_deductible_cents' => null,
            'asset_description' => '50 shares of Northfield common stock',
        ]);
});

it('receipts a single gift net of a partial refund', function () {
    $ledger = SampleLedger::create();

    $receipt = app(ReceiptDocumentService::class)->forGift($ledger->cardGift);

    expect($receipt->type)->toBe(ReceiptType::SingleGift)
        ->and($receipt->constituentId)->toBe($ledger->david->id)
        ->and($receipt->periodStart)->toBeNull()
        ->and($receipt->totalAmountCents)->toBe(15_000)
        ->and($receipt->totalTaxDeductibleCents)->toBe(15_000)
        ->and($receipt->giftIds)->toBe([$ledger->cardGift->id]);
});

it('refuses to receipt an entry that is not a posted gift', function (Closure $entry, string $message) {
    $ledger = SampleLedger::create();

    $receipt = fn () => app(ReceiptDocumentService::class)->forGift($entry($ledger));

    expect($receipt)->toThrow(InvariantViolationException::class, $message);
})->with([
    'a draft' => [fn (SampleLedger $ledger): Gift => $ledger->draft, 'A receipt can only be issued for a posted gift.'],
    'a reversal' => [fn (SampleLedger $ledger): Gift => $ledger->refund, 'A receipt can only be issued for a posted gift.'],
    'a gift reversed in full' => [fn (SampleLedger $ledger): Gift => $ledger->miskeyed, 'has been reversed in full and cannot be receipted.'],
]);

it('states a refund in the year it was made without acknowledging a gift', function () {
    $donor = Constituent::factory()->create();
    $gift = recordGift($donor, 10_000, giftDate: '2025-12-20');
    app(ReverseGiftAction::class)->handle($gift, ReversalReason::Refund, 4_000, '2026-01-05');

    $documents = app(ReceiptDocumentService::class);
    $givenIn = $documents->forConstituentYear($donor, 2025);
    $refundedIn = $documents->forConstituentYear($donor, 2026);

    expect($givenIn->totalTaxDeductibleCents)->toBe(10_000)
        ->and($givenIn->giftIds)->toBe([$gift->id])
        ->and($refundedIn->totalTaxDeductibleCents)->toBe(-4_000)
        ->and($refundedIn->giftIds)->toBe([]);
});

it('keeps each currency on its own statement', function () {
    $donor = Constituent::factory()->create();
    recordGift($donor, 10_000);
    recordGift($donor, 7_500, currency: 'CAD');

    $documents = app(ReceiptDocumentService::class);

    expect($documents->forConstituentYear($donor, 2026)->totalAmountCents)->toBe(10_000)
        ->and($documents->forConstituentYear($donor, 2026, 'CAD')->totalAmountCents)->toBe(7_500);
});

it('addresses a constituent at the household address and their primary email', function () {
    $donor = Constituent::factory()->create();
    Address::factory()->primary()->create([
        'household_id' => $donor->household_id,
        'line1' => '12 Elm Street',
        'line2' => 'Apt 4',
        'city' => 'Springfield',
        'region' => 'OR',
        'postal_code' => '97477',
    ]);
    EmailAddress::factory()->primary()->create(['constituent_id' => $donor->id, 'email' => 'donor@example.org']);
    EmailAddress::factory()->create(['constituent_id' => $donor->id, 'email' => 'other@example.org']);
    recordGift($donor, 10_000);

    $statement = app(ReceiptDocumentService::class)->forConstituentYear($donor, 2026);

    expect($statement->recipientAddress)->toBe(['12 Elm Street', 'Apt 4', 'Springfield, OR 97477'])
        ->and($statement->recipientEmail)->toBe('donor@example.org');
});

it('prefers a constituent\'s own primary address to the household\'s', function () {
    $donor = Constituent::factory()->create();
    Address::factory()->primary()->create(['household_id' => $donor->household_id, 'line1' => '12 Elm Street']);
    Address::factory()->primary()->ownedBy($donor)->create([
        'line1' => 'PO Box 9',
        'city' => 'Toronto',
        'region' => 'ON',
        'postal_code' => 'M5V 2T6',
        'country' => 'CA',
    ]);
    recordGift($donor, 10_000);

    $statement = app(ReceiptDocumentService::class)->forConstituentYear($donor, 2026);

    expect($statement->recipientAddress)->toBe(['PO Box 9', 'Toronto, ON M5V 2T6', 'CA']);
});
