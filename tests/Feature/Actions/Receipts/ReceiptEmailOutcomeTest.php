<?php

declare(strict_types=1);

use App\Actions\Receipts\IssueReceiptAction;
use App\Actions\Receipts\RecordReceiptEmailAction;
use App\Actions\Receipts\SendReceiptAction;
use App\Enums\DeliveryMethod;
use App\Models\Constituent;
use App\Models\EmailAddress;
use App\Models\Receipt;
use App\Services\Receipts\ReceiptDocumentService;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Exception\TransportException;
use Tests\Fixtures\Mail\RefusingTransport;

/*
 * What a receipt records of its email. Mail is not faked here: each message
 * is handed to a provider that accepts or refuses it, on the suite's `sync`
 * queue, so the receipt is read as it stands once the provider has answered.
 */

/**
 * The receipt of a gift from Ada, who has a primary email address.
 */
function receiptForAda(): Receipt
{
    $donor = Constituent::factory()->create(['first_name' => 'Ada', 'last_name' => 'Lovelace']);
    EmailAddress::factory()->primary()->create(['constituent_id' => $donor->id, 'email' => 'ada@example.org']);

    return app(IssueReceiptAction::class)->handle(
        app(ReceiptDocumentService::class)->forGift(recordGift($donor, 12_500)),
        DeliveryMethod::Email,
    );
}

beforeEach(function () {
    $this->travelTo('2026-12-12 10:00:00');
    organizationReadyForReceipts();
});

it('records a receipt as emailed once the mail provider has accepted the message', function () {
    emailProviderAccepts();
    $receipt = receiptForAda();

    app(SendReceiptAction::class)->handle($receipt);

    $this->assertDatabaseHas('receipts', [
        'id' => $receipt->id,
        'emailed_to' => 'ada@example.org',
        'emailed_at' => now(),
        'email_queued_at' => null,
        'email_failed_at' => null,
    ]);
    expect(app('mailer')->getSymfonyTransport()->messages())->toHaveCount(1);
});

it('records that a receipt could not be emailed when the provider refuses the message, and never as emailed', function () {
    emailProviderRefuses();
    $receipt = receiptForAda();

    expect(fn () => app(SendReceiptAction::class)->handle($receipt))->toThrow(TransportException::class, RefusingTransport::REFUSAL);

    $this->assertDatabaseHas('receipts', [
        'id' => $receipt->id,
        'emailed_to' => null,
        'emailed_at' => null,
        'email_queued_at' => null,
        'email_failed_at' => now(),
    ]);
    expect($receipt->refresh()->couldNotBeEmailed())->toBeTrue();
});

it('keeps nothing of what the provider said', function () {
    emailProviderRefuses();
    $receipt = receiptForAda();

    rescue(fn () => app(SendReceiptAction::class)->handle($receipt), report: false);

    expect(json_encode($receipt->refresh()->getAttributes()))->not->toContain('refused');
});

it('ends a failure when the receipt is sent again and accepted', function () {
    emailProviderRefuses();
    $receipt = receiptForAda();
    rescue(fn () => app(SendReceiptAction::class)->handle($receipt), report: false);

    $this->travel(1)->hours();
    emailProviderAccepts();
    app(SendReceiptAction::class)->handle($receipt);

    $this->assertDatabaseHas('receipts', [
        'id' => $receipt->id,
        'emailed_to' => 'ada@example.org',
        'emailed_at' => now(),
        'email_failed_at' => null,
    ]);
});

it('keeps when a receipt was emailed when a later email of it is refused', function () {
    emailProviderAccepts();
    $receipt = receiptForAda();
    app(SendReceiptAction::class)->handle($receipt);
    $emailedAt = now()->toDateTimeString();

    $this->travel(1)->hours();
    emailProviderRefuses();
    rescue(fn () => app(SendReceiptAction::class)->handle($receipt), report: false);

    expect($receipt->refresh())
        ->emailed_to->toBe('ada@example.org')
        ->couldNotBeEmailed()->toBeTrue()
        ->and($receipt->emailed_at?->toDateTimeString())->toBe($emailedAt)
        ->and($receipt->email_failed_at?->toDateTimeString())->toBe(now()->toDateTimeString());
});

it('records a message that something held back as not sent', function () {
    emailProviderAccepts();
    Event::listen(MessageSending::class, fn (): bool => false);
    $receipt = receiptForAda();

    app(SendReceiptAction::class)->handle($receipt);

    expect(app('mailer')->getSymfonyTransport()->messages())->toHaveCount(0);
    $this->assertDatabaseHas('receipts', ['id' => $receipt->id, 'emailed_at' => null, 'email_queued_at' => null, 'email_failed_at' => now()]);
});

it('lets only the email last asked for end the wait or mark the receipt as not sent', function () {
    emailIsSetUp();
    Mail::fake();
    $receipt = receiptForAda();
    $record = app(RecordReceiptEmailAction::class);

    app(SendReceiptAction::class)->handle($receipt);
    $first = now()->toImmutable();
    $this->travel(1)->minutes();
    app(SendReceiptAction::class)->handle($receipt);
    $second = now()->toImmutable();

    expect($record->failed($receipt, $first)->only(['email_queued_at', 'email_failed_at']))
        ->toEqual(['email_queued_at' => $second, 'email_failed_at' => null]);

    expect($record->sent($receipt, 'ada@example.org', $first))
        ->emailed_to->toBe('ada@example.org')
        ->isWaitingToBeEmailed()->toBeTrue();

    expect($record->failed($receipt, $second))
        ->isWaitingToBeEmailed()->toBeFalse()
        ->couldNotBeEmailed()->toBeTrue()
        ->emailed_to->toBe('ada@example.org');
});
