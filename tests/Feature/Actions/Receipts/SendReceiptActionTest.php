<?php

declare(strict_types=1);

use App\Actions\Receipts\IssueReceiptAction;
use App\Actions\Receipts\SendReceiptAction;
use App\Actions\Receipts\VoidReceiptAction;
use App\Enums\DeliveryMethod;
use App\Exceptions\InvariantViolationException;
use App\Mail\ReceiptMail;
use App\Models\Constituent;
use App\Models\EmailAddress;
use App\Models\Receipt;
use App\Services\Receipts\ReceiptDocumentService;
use Illuminate\Support\Facades\Mail;
use Tests\Fixtures\SampleLedger;

/**
 * A donor with a primary email address, and the receipt of their gift.
 *
 * @param  array<string, mixed>  $consent
 */
function receiptToEmail(string $email = 'ada@example.org', array $consent = []): Receipt
{
    $donor = Constituent::factory()->create(['first_name' => 'Ada', 'last_name' => 'Lovelace', ...$consent]);
    EmailAddress::factory()->primary()->create(['constituent_id' => $donor->id, 'email' => $email]);

    return app(IssueReceiptAction::class)->handle(
        app(ReceiptDocumentService::class)->forGift(recordGift($donor, 12_500)),
        DeliveryMethod::Email,
    );
}

beforeEach(function () {
    $this->travelTo('2026-12-12 10:00:00');
    organizationReadyForReceipts();
    emailIsSetUp();
    Mail::fake();
});

it('queues a receipt for the donor\'s primary address, and records that it is waiting and not that it was emailed', function () {
    $receipt = receiptToEmail();

    $waiting = app(SendReceiptAction::class)->handle($receipt);

    expect($waiting->isWaitingToBeEmailed())->toBeTrue()
        ->and($waiting->emailed_to)->toBeNull();
    $this->assertDatabaseHas('receipts', [
        'id' => $receipt->id,
        'email_queued_at' => now(),
        'email_failed_at' => null,
        'emailed_to' => null,
        'emailed_at' => null,
    ]);
    Mail::assertQueued(ReceiptMail::class, fn (ReceiptMail $mail): bool => $mail->hasTo('ada@example.org') && $mail->receipt->is($receipt));
    Mail::assertQueuedCount(1);
});

it('writes the email from the receipt as it was issued, with the PDF attached', function () {
    $mail = new ReceiptMail(receiptToEmail());

    $mail->assertHasSubject('Your gift receipt from Riverbend Community Fund')
        ->assertHasReplyTo('giving@riverbend.example')
        ->assertSeeInOrderInText(['Dear Ada Lovelace,', 'Your receipt (No. 000001) is attached as a PDF.', 'Jordan Ellis', 'Riverbend Community Fund, Inc. · EIN 12-3456789'])
        ->assertSeeInHtml('No. 000001');

    $attachment = $mail->attachments()[0];

    expect($mail->attachments())->toHaveCount(1)
        ->and($attachment->as)->toBe('receipt-000001.pdf')
        ->and($attachment->mime)->toBe('application/pdf')
        ->and($attachment->attachWith(fn () => null, fn (Closure $data): string => substr($data(), 0, 5)))->toBe('%PDF-');
});

it('emails a household\'s statement to its primary member', function () {
    $ledger = SampleLedger::create();
    EmailAddress::factory()->primary()->create(['constituent_id' => $ledger->elena->id, 'email' => 'elena@example.org']);
    EmailAddress::factory()->primary()->create(['constituent_id' => $ledger->david->id, 'email' => 'david@example.org']);
    $statement = app(IssueReceiptAction::class)->handle(
        app(ReceiptDocumentService::class)->forHouseholdYear($ledger->household, 2026),
        DeliveryMethod::Email,
    );

    app(SendReceiptAction::class)->handle($statement);

    Mail::assertQueued(ReceiptMail::class, fn (ReceiptMail $mail): bool => $mail->hasTo('elena@example.org')
        && $mail->envelope()->subject === 'Your 2026 giving statement from Riverbend Community Fund');
    Mail::assertQueuedCount(1);
});

it('emails nothing, and records nothing as emailed, until the installation sends email', function (string $mailer) {
    config(['mail.default' => $mailer]);
    $receipt = receiptToEmail();

    expect(fn () => app(SendReceiptAction::class)->handle($receipt))
        ->toThrow(InvariantViolationException::class, 'This receipt cannot be emailed: DonorOS is not set up to send email, and no mailing address.');

    Mail::assertNothingQueued();
    $this->assertDatabaseHas('receipts', ['id' => $receipt->id, 'emailed_to' => null, 'emailed_at' => null]);
})->with(['log', 'array']);

it('refuses to email a receipt that may not or cannot be emailed', function (Closure $receipt, string $message) {
    $receipt = $receipt();

    expect(fn () => app(SendReceiptAction::class)->handle($receipt))->toThrow(InvariantViolationException::class, $message);

    Mail::assertNothingQueued();
    $this->assertDatabaseHas('receipts', ['id' => $receipt->id, 'emailed_to' => null, 'emailed_at' => null]);
})->with([
    'a donor marked Do Not Email' => [
        fn () => receiptToEmail(consent: ['do_not_email' => true]),
        'This receipt cannot be emailed: Do Not Email',
    ],
    'a donor with no email address' => [
        fn () => app(IssueReceiptAction::class)->handle(
            app(ReceiptDocumentService::class)->forGift(recordGift(Constituent::factory()->create(), 12_500)),
            DeliveryMethod::PdfPrint,
        ),
        'This receipt cannot be emailed: No email address',
    ],
    'a voided receipt' => [
        function () {
            $receipt = receiptToEmail();
            app(VoidReceiptAction::class)->handle($receipt, 'Issued in error');

            return $receipt;
        },
        'Receipt 000001 is voided and cannot be sent.',
    ],
]);
