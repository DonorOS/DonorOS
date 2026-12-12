<?php

declare(strict_types=1);

namespace App\Mail;

use App\Enums\ReceiptType;
use App\Models\Receipt;
use App\Services\Receipts\ReceiptRenderService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * A receipt or statement, sent to the donor with the issued document
 * attached as a PDF. Everything it says comes from the receipt's snapshot.
 */
final class ReceiptMail extends Mailable implements ShouldQueue
{
    use Queueable;
    use SerializesModels;

    public function __construct(
        public Receipt $receipt,
    ) {}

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
