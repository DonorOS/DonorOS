<?php

declare(strict_types=1);

use App\Actions\Gifts\Data\DesignationData;
use App\Actions\Organization\Data\ReceiptSettingsData;
use App\Actions\Organization\UpdateReceiptSettingsAction;
use App\Actions\Receipts\IssueReceiptAction;
use App\Actions\Receipts\VoidReceiptAction;
use App\Enums\DeliveryMethod;
use App\Enums\PaymentMethod;
use App\Enums\ReceiptType;
use App\Exceptions\InvariantViolationException;
use App\Models\Address;
use App\Models\Constituent;
use App\Models\Fund;
use App\Models\OrganizationSetting;
use App\Models\User;
use App\Services\Receipts\ReceiptDocumentService;
use App\Services\Receipts\ReceiptRenderService;
use Tests\Fixtures\SampleLedger;

it('issues a numbered receipt for a gift and stores the document that was issued', function () {
    $this->travelTo('2026-12-12 10:00:00');
    organizationReadyForReceipts();
    $staff = User::factory()->create();
    $donor = Constituent::factory()->create(['first_name' => 'Elena', 'last_name' => 'Morales']);
    $gift = recordGift($donor, 25_000, fairMarketValueCents: 8_000);
    $document = app(ReceiptDocumentService::class)->forGift($gift);

    $receipt = app(IssueReceiptAction::class)->handle($document, DeliveryMethod::Email, $staff);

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
        'issued_at' => now(),
        'issued_by' => $staff->id,
        'voided_at' => null,
        'replaces_receipt_id' => null,
    ]);
    $this->assertDatabaseHas('gift_receipt', ['receipt_id' => $receipt->id, 'gift_id' => $gift->id]);
    expect($receipt->refresh()->snapshot)->toMatchArray([
        'type' => 'single_gift',
        'receipt_number' => 1,
        'issued_on' => '2026-12-12',
        'currency' => 'USD',
        'total_amount_cents' => 25_000,
        'total_fair_market_value_cents' => 8_000,
        'total_tax_deductible_cents' => 17_000,
    ])
        ->and($receipt->snapshot['organization'])->toEqual([
            'name' => 'Riverbend Community Fund',
            'legal_name' => 'Riverbend Community Fund, Inc.',
            'ein' => '12-3456789',
            'address' => ['200 Mill Street', 'Riverbend, OH 45202'],
            'email' => 'giving@riverbend.example',
            'phone' => '(513) 555-0100',
        ])
        ->and($receipt->body_html)
        ->toContain('No. 000001', 'Issued December 12, 2026', 'Elena Morales', 'Riverbend Community Fund, Inc.', '12-3456789')
        ->toContain('$250.00', '$80.00', '$170.00', 'Jordan Ellis', 'Executive Director');
});

it('numbers receipts consecutively', function () {
    organizationReadyForReceipts();
    $donor = Constituent::factory()->create();
    $documents = app(ReceiptDocumentService::class);
    $issue = app(IssueReceiptAction::class);

    $first = $issue->handle($documents->forGift(recordGift($donor, 10_000)), DeliveryMethod::Email);
    $second = $issue->handle($documents->forGift(recordGift($donor, 20_000)), DeliveryMethod::Letter);

    expect([$first->receipt_number, $second->receipt_number])->toBe([1, 2]);
});

it('issues a joint annual statement to a household for every member\'s gifts', function () {
    organizationReadyForReceipts();
    $ledger = SampleLedger::create();
    $document = app(ReceiptDocumentService::class)->forHouseholdYear($ledger->household, 2026);

    $receipt = app(IssueReceiptAction::class)->handle($document, DeliveryMethod::PdfPrint);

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
    organizationReadyForReceipts();
    $ledger = SampleLedger::create();
    $document = app(ReceiptDocumentService::class)->forConstituentYear($ledger->elena, 2026);

    $receipt = app(IssueReceiptAction::class)->handle($document, DeliveryMethod::Email);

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
    organizationReadyForReceipts();
    $donor = Constituent::factory()->create();
    $document = app(ReceiptDocumentService::class)->forConstituentYear($donor, 2026);

    $issue = fn () => app(IssueReceiptAction::class)->handle($document, DeliveryMethod::Email);

    expect($issue)->toThrow(InvariantViolationException::class, 'There are no gifts to receipt.');
    $this->assertDatabaseCount('receipts', 0);
});

it('refuses to issue a receipt until the organization has a legal name and an EIN', function (Closure $organization) {
    $organization();
    $document = app(ReceiptDocumentService::class)->forGift(recordGift(Constituent::factory()->create(), 10_000));

    $issue = fn () => app(IssueReceiptAction::class)->handle($document, DeliveryMethod::Email);

    expect($issue)->toThrow(InvariantViolationException::class, 'Add the organization\'s legal name and EIN in Settings before issuing receipts.');
    $this->assertDatabaseCount('receipts', 0);
    $this->assertDatabaseMissing('number_sequences', ['next_value' => 2]);
})->with([
    'no settings saved' => [fn () => null],
    'no EIN' => [fn () => organizationReadyForReceipts(ein: null)],
    'no legal name' => [fn () => organizationReadyForReceipts(legal_name: null)],
]);

it('keeps an issued receipt as it was when the donor and the organization change afterwards', function () {
    $this->travelTo('2026-12-12 10:00:00');
    organizationReadyForReceipts();
    $elena = Constituent::factory()->create(['first_name' => 'Elena', 'last_name' => 'Morales']);
    $address = Address::factory()->primary()->create(['household_id' => $elena->household_id, 'line1' => '14 Orchard Lane', 'city' => 'Riverbend', 'region' => 'OH', 'postal_code' => '45202']);
    $receipt = app(IssueReceiptAction::class)->handle(app(ReceiptDocumentService::class)->forGift(recordGift($elena, 25_000)), DeliveryMethod::PdfPrint);
    $issued = $receipt->refresh()->only(['body_html', 'snapshot', 'recipient_name', 'total_tax_deductible_cents']);

    $elena->forceFill(['last_name' => 'Okafor', 'display_name' => 'Elena Okafor'])->save();
    $address->update(['line1' => '900 Harbor Street', 'city' => 'Lakeside']);
    app(UpdateReceiptSettingsAction::class)->handle(new ReceiptSettingsData(legalName: 'Lakeside Alliance', ein: '98-7654321', signerName: 'Sam Rivera'));

    $later = $receipt->refresh();

    expect($later->only(['body_html', 'snapshot', 'recipient_name', 'total_tax_deductible_cents']))->toEqual($issued)
        ->and($later->body_html)
        ->toContain('Elena Morales', '14 Orchard Lane', 'Riverbend, OH 45202', 'Riverbend Community Fund, Inc.', '12-3456789', 'Jordan Ellis')
        ->not->toContain('Okafor')
        ->not->toContain('900 Harbor Street')
        ->not->toContain('Lakeside Alliance')
        ->not->toContain('98-7654321')
        ->and($later->snapshot['recipient']['address'])->toBe(['14 Orchard Lane', 'Riverbend, OH 45202'])
        ->and(app(ReceiptRenderService::class)->pdf($later->body_html))->toStartWith('%PDF-');
});

it('states the tax status in the organization\'s own wording, on the document and in its PDF', function () {
    organizationReadyForReceipts(
        receipt_tax_status: '{legal_name} is a social welfare organization under Section 501(c)(4) of the Internal Revenue Code. EIN {ein}.',
    );
    $document = app(ReceiptDocumentService::class)->forGift(recordGift(Constituent::factory()->create(), 10_000));

    $receipt = app(IssueReceiptAction::class)->handle($document, DeliveryMethod::PdfPrint);

    $sentence = 'Riverbend Community Fund, Inc. is a social welfare organization under Section 501(c)(4) of the Internal Revenue Code. EIN 12-3456789.';

    expect($receipt->snapshot['statements']['tax_status'])->toBe($sentence)
        ->and($receipt->body_html)->toContain($sentence)->not->toContain('501(c)(3)')
        ->and(pdfText(app(ReceiptRenderService::class)->pdf($receipt->body_html)))->toContain($sentence)->not->toContain('501(c)(3)');
});

it('states what the donor received in return', function (array $gift, array $settings, array $expected, array $absent) {
    organizationReadyForReceipts(...$settings);
    $document = app(ReceiptDocumentService::class)->forGift(recordGift(Constituent::factory()->create(), ...$gift));

    $receipt = app(IssueReceiptAction::class)->handle($document, DeliveryMethod::PdfPrint);

    expect($receipt->body_html)->toContain(
        'Riverbend Community Fund, Inc. is exempt from federal income tax under Section 501(c)(3) of the Internal Revenue Code. EIN 12-3456789.',
        ...$expected,
    );

    foreach ($absent as $text) {
        expect($receipt->body_html)->not->toContain($text);
    }
})->with([
    'nothing, in the standard wording' => [
        [10_000],
        [],
        ['No goods or services were provided in exchange for this contribution.'],
        ['estimated fair market value'],
    ],
    'nothing, in the organization\'s own wording' => [
        [10_000],
        ['receipt_disclosure' => 'You received no goods or services for this gift.'],
        ['You received no goods or services for this gift.'],
        ['No goods or services were provided in exchange for this contribution.'],
    ],
    'goods or services with a fair market value' => [
        [25_000, 'fairMarketValueCents' => 8_000],
        ['receipt_disclosure' => 'You received no goods or services for this gift.'],
        ['In exchange for this contribution of $250.00 you received goods or services with an estimated fair market value of $80.00. The tax-deductible amount is $170.00.'],
        ['You received no goods or services for this gift.'],
    ],
    'a deductible amount set below the gift' => [
        [25_000, 'taxDeductibleCents' => 20_000],
        [],
        ['Of this contribution of $250.00, $200.00 is tax-deductible.'],
        ['No goods or services were provided'],
    ],
    'a deductible amount set below the gift, whatever the organization\'s own wording says' => [
        [25_000, 'taxDeductibleCents' => 20_000],
        ['receipt_disclosure' => 'You received no goods or services for this gift.'],
        ['Of this contribution of $250.00, $200.00 is tax-deductible.'],
        ['You received no goods or services for this gift.', 'No goods or services were provided'],
    ],
    'a non-cash gift, described without a value' => [
        [500_000, 'paymentMethod' => PaymentMethod::Stock, 'assetDescription' => '40 shares of Northfield common stock'],
        [],
        ['40 shares of Northfield common stock', 'Not stated on this receipt', 'A non-cash contribution is described without a stated value.'],
        ['$5,000.00'],
    ],
]);

it('names the fund a gift was designated to', function () {
    organizationReadyForReceipts();
    $building = Fund::factory()->create(['name' => 'Building Fund']);
    $gift = recordGift(Constituent::factory()->create(), 10_000, designations: [new DesignationData($building)]);

    $receipt = app(IssueReceiptAction::class)->handle(app(ReceiptDocumentService::class)->forGift($gift), DeliveryMethod::Email);

    expect($receipt->body_html)->toContain('Designation', 'Building Fund', 'Mar 15, 2026', 'Check')
        ->and($receipt->snapshot['lines'][0]['designation'])->toBe('Building Fund');
});

it('refuses a second receipt for a gift that has one in force', function () {
    organizationReadyForReceipts();
    $gift = recordGift(Constituent::factory()->create(), 10_000);
    $documents = app(ReceiptDocumentService::class);
    $first = app(IssueReceiptAction::class)->handle($documents->forGift($gift), DeliveryMethod::Email);

    $again = fn () => app(IssueReceiptAction::class)->handle($documents->forGift($gift), DeliveryMethod::Email);

    expect($again)->toThrow(InvariantViolationException::class, 'This gift already has receipt 000001. Void that receipt to issue another.');
    $this->assertDatabaseCount('receipts', 1);

    app(VoidReceiptAction::class)->handle($first, 'Wrong address');
    $second = app(IssueReceiptAction::class)->handle($documents->forGift($gift), DeliveryMethod::Email);

    expect($second->receipt_number)->toBe(2);
});

it('refuses a second statement for the same recipient and year, and allows one for each', function () {
    organizationReadyForReceipts();
    $ledger = SampleLedger::create();
    $documents = app(ReceiptDocumentService::class);
    $issue = app(IssueReceiptAction::class);
    $issue->handle($documents->forConstituentYear($ledger->elena, 2026), DeliveryMethod::Email);

    $again = fn () => $issue->handle($documents->forConstituentYear($ledger->elena, 2026), DeliveryMethod::Email);

    expect($again)->toThrow(InvariantViolationException::class, 'A statement for this period was already issued as 000001. Void it to issue another.');

    $issue->handle($documents->forConstituentYear($ledger->sam, 2026), DeliveryMethod::Email);
    $issue->handle($documents->forHouseholdYear($ledger->household, 2026), DeliveryMethod::PdfPrint);

    expect(OrganizationSetting::query()->count())->toBe(1);
    $this->assertDatabaseCount('receipts', 3);
});
