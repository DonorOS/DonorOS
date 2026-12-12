<?php

declare(strict_types=1);

namespace App\Actions\Receipts;

use App\Enums\DeliveryMethod;
use App\Exceptions\InvariantViolationException;
use App\Models\Receipt;
use App\Models\User;
use App\Services\Receipts\Data\ReceiptDocument;
use App\Services\Receipts\NumberSequenceService;
use Illuminate\Support\Facades\DB;

/**
 * Issues a numbered receipt and stores exactly what was sent.
 *
 * The figures come from a `ReceiptDocument`, which is built from hard credit
 * only. The rendered document is stored with the receipt, so a reprint
 * reproduces the original even after names, addresses, or gifts have changed.
 */
final class IssueReceiptAction
{
    public function __construct(
        private readonly NumberSequenceService $sequences,
    ) {}

    /**
     * @param  string  $bodyHtml  The rendered document, as sent.
     *
     * @throws InvariantViolationException
     */
    public function handle(
        ReceiptDocument $document,
        string $bodyHtml,
        DeliveryMethod $deliveryMethod,
        ?User $issuedBy = null,
    ): Receipt {
        if ($document->giftIds === []) {
            throw new InvariantViolationException('There are no gifts to receipt.');
        }

        if (blank($bodyHtml)) {
            throw new InvariantViolationException('A receipt is stored with the document that was sent.');
        }

        return DB::transaction(function () use ($document, $bodyHtml, $deliveryMethod, $issuedBy): Receipt {
            $receipt = Receipt::create([
                'receipt_number' => $this->sequences->next(NumberSequenceService::RECEIPT),
                'type' => $document->type,
                'constituent_id' => $document->constituentId,
                'household_id' => $document->householdId,
                'delivery_method' => $deliveryMethod,
                'period_start' => $document->periodStart,
                'period_end' => $document->periodEnd,
                'currency' => $document->currency,
                'total_amount_cents' => $document->totalAmountCents,
                'total_tax_deductible_cents' => $document->totalTaxDeductibleCents,
                'recipient_name' => $document->recipientName,
                'snapshot' => $document->toSnapshot(),
                'body_html' => $bodyHtml,
                'issued_at' => now(),
                'issued_by' => $issuedBy?->id,
            ]);

            $receipt->gifts()->attach($document->giftIds);

            return $receipt;
        });
    }
}
