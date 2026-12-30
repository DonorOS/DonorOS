<?php

declare(strict_types=1);

use App\Actions\Receipts\IssueReceiptAction;
use App\Actions\Receipts\RecordReceiptEmailAction;
use App\Actions\Receipts\SendReceiptAction;
use App\Enums\DeliveryMethod;
use App\Filament\Resources\Gifts\Pages\ViewGift;
use App\Mail\ReceiptMail;
use App\Models\Constituent;
use App\Models\EmailAddress;
use App\Models\Gift;
use App\Models\GiftBatch;
use App\Models\OrganizationSetting;
use App\Models\Receipt;
use App\Models\User;
use App\Services\Organization\OrganizationSettingsService;
use App\Services\Receipts\ReceiptDocumentService;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Mail;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/**
 * A gift's page, opened to work with its receipts.
 */
function giftReceipts(Gift $gift, ?User $staff = null): Testable
{
    return Livewire::actingAs($staff ?? User::factory()->create())
        ->test(ViewGift::class, ['record' => $gift->getRouteKey()]);
}

/**
 * A posted gift of $125.00 from Ada Lovelace, who has the email address
 * when one is given.
 *
 * @param  array<string, mixed>  $consent
 */
function giftFromAda(?string $email = 'ada@example.org', array $consent = []): Gift
{
    $ada = Constituent::factory()->create(['first_name' => 'Ada', 'last_name' => 'Lovelace', ...$consent]);

    if ($email !== null) {
        EmailAddress::factory()->primary()->create(['constituent_id' => $ada->id, 'email' => $email]);
    }

    return recordGift($ada, 12_500);
}

/**
 * Issue the receipt of a gift, to print.
 */
function printedReceipt(Gift $gift): Receipt
{
    return app(IssueReceiptAction::class)->handle(app(ReceiptDocumentService::class)->forGift($gift), DeliveryMethod::PdfPrint);
}

beforeEach(function () {
    $this->travelTo('2026-12-12 10:00:00');
    organizationReadyForReceipts();
    emailIsSetUp();
    Mail::fake();
});

it('offers a receipt for a posted gift that has none', function (Closure $gift, bool $offered) {
    $page = giftReceipts($gift());

    $offered ? $page->assertActionVisible('issueReceipt') : $page->assertActionHidden('issueReceipt');
})->with([
    'a posted gift' => [fn () => giftFromAda(), true],
    'a draft in a batch' => [fn () => recordGift(Constituent::factory()->create(), 12_500, batch: GiftBatch::factory()->create()), false],
    'a gift with a receipt in force' => [function () {
        $gift = giftFromAda();
        printedReceipt($gift);

        return $gift;
    }, false],
]);

it('issues a receipt and emails it to the donor', function () {
    $staff = User::factory()->create();
    $gift = giftFromAda();

    giftReceipts($gift, $staff)
        ->mountAction('issueReceipt')
        ->assertSchemaStateSet(['delivery' => 'email'])
        ->callMountedAction()
        ->assertHasNoFormErrors()
        ->assertNotified('Receipt 000001 issued');

    $this->assertDatabaseHas('receipts', [
        'receipt_number' => 1,
        'constituent_id' => $gift->donor_id,
        'delivery_method' => DeliveryMethod::Email->value,
        'total_tax_deductible_cents' => 12_500,
        'issued_by' => $staff->id,
        'email_queued_at' => now(),
        'emailed_to' => null,
    ]);
    Mail::assertQueued(ReceiptMail::class, fn (ReceiptMail $mail): bool => $mail->hasTo('ada@example.org'));
    expect($gift->refresh()->receiptInForce()?->receipt_number)->toBe(1);
});

it('issues a receipt to print when that is chosen', function () {
    $gift = giftFromAda();

    giftReceipts($gift)->callAction('issueReceipt', data: ['delivery' => 'print'])->assertNotified('Receipt 000001 issued');

    $this->assertDatabaseHas('receipts', ['receipt_number' => 1, 'delivery_method' => DeliveryMethod::PdfPrint->value, 'emailed_to' => null]);
    Mail::assertNothingQueued();
});

it('offers only print for a donor who may not or cannot be emailed', function (Closure $gift) {
    $gift = $gift();

    giftReceipts($gift)
        ->mountAction('issueReceipt')
        ->assertSchemaStateSet(['delivery' => 'print'])
        ->setActionData(['delivery' => 'email'])
        ->callMountedAction()
        ->assertHasFormErrors(['delivery']);

    $this->assertDatabaseCount('receipts', 0);
    Mail::assertNothingQueued();
})->with([
    'marked Do Not Email' => [fn () => giftFromAda(consent: ['do_not_email' => true])],
    'no email address' => [fn () => giftFromAda(email: null)],
]);

it('offers only print, and says why, until the installation sends email', function () {
    config(['mail.default' => 'log']);
    $gift = giftFromAda();

    giftReceipts($gift)
        ->mountAction('issueReceipt')
        ->assertSchemaStateSet(['delivery' => 'print'])
        ->assertMountedActionModalSee('Email is not offered: DonorOS is not set up to send email')
        ->callMountedAction()
        ->assertHasNoFormErrors()
        ->assertNotified('Receipt 000001 issued');

    $this->assertDatabaseHas('receipts', ['receipt_number' => 1, 'delivery_method' => DeliveryMethod::PdfPrint->value, 'emailed_to' => null, 'emailed_at' => null]);
    Mail::assertNothingQueued();
});

it('issues nothing until the organization has a legal name and an EIN', function () {
    OrganizationSetting::query()->update(['legal_name' => null]);
    app(OrganizationSettingsService::class)->forget();
    $gift = giftFromAda();

    giftReceipts($gift)
        ->callAction('issueReceipt', data: ['delivery' => 'print'])
        ->assertNotified('That could not be saved');

    $this->assertDatabaseCount('receipts', 0);
});

it('shows the preview with a readiness note, or the receipt itself', function (array $view, array $seen, array $unseen) {
    $this->actingAs(User::factory()->create());

    $page = $this->view('filament.app.receipts.preview', $view);

    foreach ($seen as $text) {
        $page->assertSee($text, false);
    }

    foreach ($unseen as $text) {
        $page->assertDontSee($text, false);
    }
})->with([
    'ready' => [
        ['html' => '<p>Receipt body</p>', 'ready' => true, 'problem' => null],
        ['Receipt preview'],
        ['Receipts need the organization\'s legal name and EIN'],
    ],
    'not ready' => [
        ['html' => '<p>Receipt body</p>', 'ready' => false, 'problem' => null],
        ['Receipts need the organization\'s legal name and EIN', 'Open Settings'],
        [],
    ],
    'nothing to receipt' => [
        ['html' => null, 'ready' => true, 'problem' => 'There are no gifts to receipt for this period.'],
        ['There are no gifts to receipt for this period.'],
        ['Receipt preview'],
    ],
]);

it('keeps the history of a gift\'s receipts, with a way to download each', function () {
    $gift = giftFromAda();
    $receipt = printedReceipt($gift);

    giftReceipts($gift)
        ->assertSeeInOrder(['Receipts', 'No. 000001', 'Dec 12, 2026', 'Download PDF', 'Resend email', 'Void or reissue'])
        ->assertSeeHtml(route('filament.app.receipts.pdf', ['receipt' => $receipt]));
});

it('emails a receipt again from its history', function () {
    $gift = giftFromAda();
    $receipt = printedReceipt($gift);

    giftReceipts($gift)
        ->callAction('resendReceipt', arguments: ['receipt' => $receipt->id])
        ->assertNotified(Notification::make()->success()->title('Receipt on its way')->body('It is waiting to be emailed. Its line on this page says when it has gone.'));

    $this->assertDatabaseHas('receipts', ['id' => $receipt->id, 'email_queued_at' => now(), 'emailed_to' => null, 'emailed_at' => null]);
    Mail::assertQueuedCount(1);
});

it('says of a receipt\'s email only what has happened to it', function () {
    $gift = giftFromAda();
    $receipt = app(SendReceiptAction::class)->handle(printedReceipt($gift));

    giftReceipts($gift)
        ->assertSee('Waiting to be emailed since Dec 12, 2026 10:00 am')
        ->assertDontSee('Emailed to')
        ->assertDontSee('Could not be emailed');

    app(RecordReceiptEmailAction::class)->sent($receipt, 'ada@example.org');

    giftReceipts($gift)
        ->assertSee('Emailed to ada@example.org on Dec 12, 2026')
        ->assertDontSee('Waiting to be emailed')
        ->assertDontSee('Could not be emailed');
});

it('says that a receipt could not be emailed, and offers to send it again', function () {
    $gift = giftFromAda();
    $receipt = app(SendReceiptAction::class)->handle(printedReceipt($gift));
    app(RecordReceiptEmailAction::class)->failed($receipt);

    giftReceipts($gift)
        ->assertSeeInOrder(['No. 000001', 'Could not be emailed on Dec 12, 2026. Send it again, or download the PDF to print and mail.', 'Download PDF', 'Resend email'])
        ->assertDontSee('Emailed to')
        ->assertDontSee('Waiting to be emailed');
});

it('keeps saying when a receipt was emailed while a later email of it waits or has failed', function () {
    $gift = giftFromAda();
    $receipt = printedReceipt($gift);
    app(SendReceiptAction::class)->handle($receipt);
    app(RecordReceiptEmailAction::class)->sent($receipt, 'ada@example.org');

    $this->travelTo('2026-12-20 15:30:00');
    app(SendReceiptAction::class)->handle($receipt);

    giftReceipts($gift)->assertSeeInOrder(['Emailed to ada@example.org on Dec 12, 2026', 'Waiting to be emailed again since Dec 20, 2026 3:30 pm']);

    app(RecordReceiptEmailAction::class)->failed($receipt);

    giftReceipts($gift)->assertSeeInOrder(['Emailed to ada@example.org on Dec 12, 2026', 'Could not be emailed on Dec 20, 2026.']);
});

it('does not offer to email a receipt again until the installation sends email', function () {
    config(['mail.default' => 'log']);
    $gift = giftFromAda();
    $receipt = printedReceipt($gift);

    giftReceipts($gift)
        ->assertSee('Download PDF')
        ->assertDontSee('Resend email')
        ->assertActionHidden('resendReceipt', arguments: ['receipt' => $receipt->id]);
});

it('says why a receipt cannot be emailed again', function () {
    $gift = giftFromAda(consent: ['do_not_email' => true]);
    $receipt = printedReceipt($gift);

    giftReceipts($gift)
        ->callAction('resendReceipt', arguments: ['receipt' => $receipt->id])
        ->assertNotified('That could not be saved');

    Mail::assertNothingQueued();
});

it('voids a receipt and issues a corrected one in its place', function () {
    $gift = giftFromAda();
    $receipt = printedReceipt($gift);

    giftReceipts($gift)
        ->callAction('voidReceipt', data: ['reason' => 'Name misspelled', 'reissue' => true], arguments: ['receipt' => $receipt->id])
        ->assertNotified('Receipt 000002 issued');

    $this->assertDatabaseHas('receipts', ['id' => $receipt->id, 'void_reason' => 'Name misspelled', 'voided_at' => now()]);
    $this->assertDatabaseHas('receipts', ['receipt_number' => 2, 'replaces_receipt_id' => $receipt->id, 'voided_at' => null]);

    giftReceipts($gift)
        ->assertSeeInOrder(['No. 000002', 'No. 000001', 'Void', 'Voided Dec 12, 2026: Name misspelled', 'Replaced by No. 000002'])
        ->assertActionHidden('issueReceipt');
});

it('voids a receipt without replacing it, and offers a new one', function () {
    $gift = giftFromAda();
    $receipt = printedReceipt($gift);

    giftReceipts($gift)
        ->callAction('voidReceipt', data: ['reason' => 'Issued in error', 'reissue' => false], arguments: ['receipt' => $receipt->id])
        ->assertNotified('Receipt 000001 voided');

    $this->assertDatabaseCount('receipts', 1);
    $this->assertDatabaseHas('receipts', ['id' => $receipt->id, 'void_reason' => 'Issued in error']);

    giftReceipts($gift)->assertActionVisible('issueReceipt');
});

it('asks for a reason before voiding', function () {
    $gift = giftFromAda();
    $receipt = printedReceipt($gift);

    giftReceipts($gift)
        ->callAction('voidReceipt', data: ['reason' => ''], arguments: ['receipt' => $receipt->id])
        ->assertHasFormErrors(['reason' => 'required']);

    $this->assertDatabaseHas('receipts', ['id' => $receipt->id, 'voided_at' => null]);
});

it('acts only on the receipts of the gift on the page', function () {
    $gift = giftFromAda();
    $other = printedReceipt(recordGift(Constituent::factory()->create(), 5_000));

    giftReceipts($gift)->callAction('voidReceipt', data: ['reason' => 'Not this gift', 'reissue' => false], arguments: ['receipt' => $other->id]);
    giftReceipts($gift)->callAction('resendReceipt', arguments: ['receipt' => $other->id]);

    $this->assertDatabaseHas('receipts', ['id' => $other->id, 'voided_at' => null, 'emailed_at' => null]);
    Mail::assertNothingQueued();
});
