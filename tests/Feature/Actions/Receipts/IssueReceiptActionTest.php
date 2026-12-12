<?php

declare(strict_types=1);

use App\Actions\Receipts\IssueReceiptAction;
use App\Enums\DeliveryMethod;
use App\Enums\ReceiptType;
use App\Exceptions\InvariantViolationException;
use App\Models\Constituent;
use App\Models\User;
use App\Services\Receipts\ReceiptDocumentService;
use Tests\Fixtures\SampleLedger;

it('issues a numbered receipt for a gift and stores exactly what was sent', function () {
    $this->freezeTime();
    $staff = User::factory()->create();
    $donor = Constituent::factory()->create(['first_name' => 'Elena', 'last_name' => 'Morales']);
    $gift = recordGift($donor, 25_000, fairMarketValueCents: 8_000);
    $document = app(ReceiptDocumentService::class)->forGift($gift);

    $receipt = app(IssueReceiptAction::class)->handle($document, '<p>Thank you, Elena.</p>', DeliveryMethod::Email, $staff);

    $this->assertDatabaseHas('receipts', [
        'id' => $receipt->id,
        'receipt_number' => 1,
        'type' => ReceiptType::SingleGift,
        'constituent_id' => $donor->id,
        'household_id' => null,
        'delivery_method' => DeliveryMethod::Email,
        'period_start' => null,
        'period_end' => null,
        'currency' => 'USD',
        'total_amount_cents' => 25_000,
        'total_tax_deductible_cents' => 17_000,
        'recipient_name' => 'Elena Morales',
        'body_html' => '<p>Thank you, Elena.</p>',
        'issued_at' => now(),
        'issued_by' => $staff->id,
        'voided_at' => null,
    ]);
    $this->assertDatabaseHas('gift_receipt', ['receipt_id' => $receipt->id, 'gift_id' => $gift->id]);
    expect($receipt->refresh()->snapshot)->toMatchArray([
        'type' => 'single_gift',
        'currency' => 'USD',
        'total_amount_cents' => 25_000,
        'total_tax_deductible_cents' => 17_000,
    ]);
});

it('numbers receipts consecutively', function () {
    $donor = Constituent::factory()->create();
    $documents = app(ReceiptDocumentService::class);
    $issue = app(IssueReceiptAction::class);

    $first = $issue->handle($documents->forGift(recordGift($donor, 10_000)), '<p>First</p>', DeliveryMethod::Email);
    $second = $issue->handle($documents->forGift(recordGift($donor, 20_000)), '<p>Second</p>', DeliveryMethod::Letter);

    expect([$first->receipt_number, $second->receipt_number])->toBe([1, 2]);
});

it('issues a joint annual statement to a household for every member\'s gifts', function () {
    $ledger = SampleLedger::create();
    $document = app(ReceiptDocumentService::class)->forHouseholdYear($ledger->household, 2026);

    $receipt = app(IssueReceiptAction::class)->handle($document, '<p>Your 2026 giving</p>', DeliveryMethod::PdfPrint);

    $this->assertDatabaseHas('receipts', [
        'id' => $receipt->id,
        'type' => ReceiptType::AnnualStatement,
        'constituent_id' => null,
        'household_id' => $ledger->household->id,
        'period_start' => '2026-01-01',
        'period_end' => '2026-12-31',
        'total_amount_cents' => 145_000,
        'total_tax_deductible_cents' => 137_000,
        'recipient_name' => 'Elena and David Morales',
    ]);
    expect($receipt->gifts()->orderBy('gifts.id')->pluck('gifts.id')->all())->toBe([
        $ledger->pledgePayment->id,
        $ledger->galaTicket->id,
        $ledger->corrected->id,
        $ledger->cardGift->id,
    ]);
});

it('issues an individual annual statement that leaves out soft credits and a spouse\'s gifts', function () {
    $ledger = SampleLedger::create();
    $document = app(ReceiptDocumentService::class)->forConstituentYear($ledger->elena, 2026);

    $receipt = app(IssueReceiptAction::class)->handle($document, '<p>Your 2026 giving</p>', DeliveryMethod::Email);

    $this->assertDatabaseHas('receipts', [
        'id' => $receipt->id,
        'constituent_id' => $ledger->elena->id,
        'total_amount_cents' => 105_000,
        'total_tax_deductible_cents' => 105_000,
    ]);
    $this->assertDatabaseMissing('gift_receipt', ['receipt_id' => $receipt->id, 'gift_id' => $ledger->dafGrant->id]);
    $this->assertDatabaseMissing('gift_receipt', ['receipt_id' => $receipt->id, 'gift_id' => $ledger->galaTicket->id]);
});

it('refuses to issue a receipt that acknowledges no gift', function () {
    $donor = Constituent::factory()->create();
    $document = app(ReceiptDocumentService::class)->forConstituentYear($donor, 2026);

    $issue = fn () => app(IssueReceiptAction::class)->handle($document, '<p>Your 2026 giving</p>', DeliveryMethod::Email);

    expect($issue)->toThrow(InvariantViolationException::class, 'There are no gifts to receipt.');
    $this->assertDatabaseCount('receipts', 0);
});

it('refuses to issue a receipt without the document that was sent', function () {
    $document = app(ReceiptDocumentService::class)->forGift(recordGift(Constituent::factory()->create(), 10_000));

    $issue = fn () => app(IssueReceiptAction::class)->handle($document, '  ', DeliveryMethod::Email);

    expect($issue)->toThrow(InvariantViolationException::class, 'A receipt is stored with the document that was sent.');
    $this->assertDatabaseCount('receipts', 0);
});
