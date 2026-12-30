<?php

declare(strict_types=1);

namespace App\Mail;

use App\Actions\Receipts\RecordReceiptEmailAction;
use App\Enums\ReceiptType;
use App\Models\Receipt;
use App\Services\Demo\DemoMode;
use App\Services\Receipts\ReceiptRenderService;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Mail\Factory;
use Illuminate\Contracts\Mail\Mailer;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Mail\SentMessage;
use Illuminate\Queue\SerializesModels;
use Throwable;

/**
 * A receipt or statement, sent to the donor with the issued document
 * attached as a PDF. Everything it says comes from the receipt's snapshot.
 *
 * The message records what became of it: the receipt is marked as emailed
 * once the mail provider has accepted it, and as not sent when the queue
 * gives up on it.
 */
final class ReceiptMail extends Mailable implements ShouldQueue
{
    use Queueable;
    use SerializesModels;

    /**
     * @param  CarbonImmutable|null  $askedAt  When this email was asked for, as the receipt recorded it.
     */
    public function __construct(
        public Receipt $receipt,
        public ?CarbonImmutable $askedAt = null,
    ) {}

    /**
     * Send the message, and record on the receipt that the provider took
     * it. A message that something held back was not sent, and is recorded
     * so, except on a public demo, which holds every message back and shows
     * the receipt as it would be.
     *
     * @param  Factory|Mailer  $mailer
     */
    public function send($mailer): ?SentMessage
    {
        $sent = parent::send($mailer);
        $address = $this->to[0]['address'] ?? null;
        $record = app(RecordReceiptEmailAction::class);

        if ($address !== null && ($sent !== null || app(DemoMode::class)->isEnabled())) {
            $record->sent($this->receipt, $address, $this->askedAt);
        } else {
            $record->failed($this->receipt, $this->askedAt);
        }

        return $sent;
    }

    /**
     * The queue has given up on the message.
     */
    public function failed(Throwable $exception): void
    {
        app(RecordReceiptEmailAction::class)->failed($this->receipt, $this->askedAt);
    }

    public function envelope(): Envelope
    {
        $organization = (string) data_get($this->receipt->snapshot, 'organization.name', config('app.name'));
        $replyTo = data_get($this->receipt->snapshot, 'organization.email');

        return new Envelope(
            replyTo: filled($replyTo) ? [new Address((string) $replyTo, $organization)] : [],
            subject: $this->receipt->type === ReceiptType::AnnualStatement
                ? "Your {$this->receipt->taxYear()} giving statement from {$organization}"
                : "Your gift receipt from {$organization}",
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'mail.receipt',
            text: 'mail.receipt-text',
            with: [
                'snapshot' => $this->receipt->snapshot,
                'number' => $this->receipt->formattedNumber(),
                'isStatement' => $this->receipt->type === ReceiptType::AnnualStatement,
                'year' => $this->receipt->taxYear(),
            ],
        );
    }

    /**
     * @return list<Attachment>
     */
    public function attachments(): array
    {
        $html = $this->receipt->body_html;

        return [
            Attachment::fromData(fn (): string => app(ReceiptRenderService::class)->pdf($html), $this->receipt->pdfFilename())
                ->withMime('application/pdf'),
        ];
    }
}
