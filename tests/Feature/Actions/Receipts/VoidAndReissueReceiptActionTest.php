<?php

declare(strict_types=1);

use App\Actions\Gifts\ReverseGiftAction;
use App\Actions\Receipts\IssueReceiptAction;
use App\Actions\Receipts\ReissueReceiptAction;
use App\Actions\Receipts\VoidReceiptAction;
use App\Enums\DeliveryMethod;
use App\Enums\ReceiptType;
use App\Enums\ReversalReason;
use App\Exceptions\InvariantViolationException;
use App\Models\Constituent;
use App\Models\Gift;
use App\Models\Receipt;
use App\Models\User;
use App\Services\Receipts\ReceiptDocumentService;
use Tests\Fixtures\SampleLedger;

/**
 * Issue the receipt of one gift, to be emailed.
 */
function receiptFor(Gift $gift): Receipt
{
    return app(IssueReceiptAction::class)->handle(app(ReceiptDocumentService::class)->forGift($gift), DeliveryMethod::Email);
}

beforeEach(function () {
    $this->travelTo('2026-12-12 10:00:00');
    organizationReadyForReceipts();
});

it('voids a receipt, keeps it on record, and returns its gift to the queue', function () {
    $gift = recordGift(Constituent::factory()->create(), 10_000);
    $receipt = receiptFor($gift);

    app(VoidReceiptAction::class)->handle($receipt, '  Sent to the wrong address ');

    $this->assertDatabaseHas('receipts', [
        'id' => $receipt->id,
        'receipt_number' => 1,
        'voided_at' => now(),
        'void_reason' => 'Sent to the wrong address',
    ]);
    $this->assertDatabaseHas('gift_receipt', ['receipt_id' => $receipt->id, 'gift_id' => $gift->id]);
    expect(Gift::query()->unacknowledged()->pluck('gifts.id')->all())->toBe([$gift->id])
        ->and($gift->refresh()->receiptInForce())->toBeNull();
});

it('refuses to void a receipt without a reason or twice', function () {
    $receipt = receiptFor(recordGift(Constituent::factory()->create(), 10_000));

    expect(fn () => app(VoidReceiptAction::class)->handle($receipt, '   '))
        ->toThrow(InvariantViolationException::class, 'Say why the receipt is being voided.');

    app(VoidReceiptAction::class)->handle($receipt, 'Issued in error');

    expect(fn () => app(VoidReceiptAction::class)->handle($receipt, 'Again'))
        ->toThrow(InvariantViolationException::class, 'Receipt 000001 is already voided.');
    $this->assertDatabaseHas('receipts', ['id' => $receipt->id, 'void_reason' => 'Issued in error']);
});

it('reissues a receipt under a new number that names the one it replaces', function () {
    $staff = User::factory()->create();
    $donor = Constituent::factory()->create(['first_name' => 'Elena', 'last_name' => 'Morales']);
    $gift = recordGift($donor, 20_000);
    $original = receiptFor($gift);
    $originalBody = $original->body_html;
    $donor->forceFill(['last_name' => 'Okafor', 'display_name' => 'Elena Okafor'])->save();

    $reissued = app(ReissueReceiptAction::class)->handle($original, 'Name corrected', issuedBy: $staff);

    $this->assertDatabaseHas('receipts', ['id' => $original->id, 'voided_at' => now(), 'void_reason' => 'Name corrected', 'body_html' => $originalBody]);
    $this->assertDatabaseHas('receipts', [
        'id' => $reissued->id,
        'receipt_number' => 2,
        'type' => ReceiptType::SingleGift,
        'replaces_receipt_id' => $original->id,
        'delivery_method' => DeliveryMethod::Email,
        'recipient_name' => 'Elena Okafor',
        'issued_by' => $staff->id,
        'voided_at' => null,
    ]);
    expect($reissued->body_html)->toContain('No. 000002', 'Elena Okafor', 'This document replaces No. 000001, which has been voided.')
        ->and($gift->refresh()->receiptInForce()?->id)->toBe($reissued->id)
        ->and($original->refresh()->replacedBy?->id)->toBe($reissued->id);
    $this->assertDatabaseCount('receipts', 2);
});

it('reissues a receipt net of a refund made since it was issued', function () {
    $gift = recordGift(Constituent::factory()->create(), 20_000);
    $original = receiptFor($gift);
    app(ReverseGiftAction::class)->handle($gift, ReversalReason::Refund, amountCents: 5_000);

    $reissued = app(ReissueReceiptAction::class)->handle($original, 'Part of the gift was refunded', DeliveryMethod::PdfPrint);

    expect($reissued->only(['total_amount_cents', 'total_tax_deductible_cents']))->toBe(['total_amount_cents' => 15_000, 'total_tax_deductible_cents' => 15_000])
        ->and($reissued->delivery_method)->toBe(DeliveryMethod::PdfPrint)
        ->and($original->refresh()->total_amount_cents)->toBe(20_000);
});

it('reissues an annual statement for the same recipient and year', function (string $recipient, int $totalCents) {
    $ledger = SampleLedger::create();
    $documents = app(ReceiptDocumentService::class);
    $document = $recipient === 'household'
        ? $documents->forHouseholdYear($ledger->household, 2026)
        : $documents->forConstituentYear($ledger->elena, 2026);
    $original = app(IssueReceiptAction::class)->handle($document, DeliveryMethod::PdfPrint);

    $reissued = app(ReissueReceiptAction::class)->handle($original, 'Address corrected');

    expect($reissued->only(['type', 'constituent_id', 'household_id', 'total_amount_cents', 'replaces_receipt_id']))->toBe([
        'type' => ReceiptType::AnnualStatement,
        'constituent_id' => $original->constituent_id,
        'household_id' => $original->household_id,
        'total_amount_cents' => $totalCents,
        'replaces_receipt_id' => $original->id,
    ])
        ->and([$reissued->period_start?->toDateString(), $reissued->period_end?->toDateString()])->toBe(['2026-01-01', '2026-12-31'])
        ->and($original->refresh()->isVoided())->toBeTrue();
})->with([
    'a joint household statement' => ['household', 145_000],
    'an individual statement' => ['constituent', 105_000],
]);

it('leaves the receipt in force when there is nothing left to reissue', function () {
    $gift = recordGift(Constituent::factory()->create(), 20_000);
    $original = receiptFor($gift);
    app(ReverseGiftAction::class)->handle($gift, ReversalReason::EntryError);

    $reissue = fn () => app(ReissueReceiptAction::class)->handle($original, 'Reversed');

    expect($reissue)->toThrow(InvariantViolationException::class, "Gift {$gift->id} has been reversed in full and cannot be receipted.");
    $this->assertDatabaseHas('receipts', ['id' => $original->id, 'voided_at' => null, 'void_reason' => null]);
    $this->assertDatabaseCount('receipts', 1);
});
