<?php

declare(strict_types=1);

namespace App\Actions\Receipts;

use App\Enums\DeliveryMethod;
use App\Enums\ReceiptType;
use App\Exceptions\InvariantViolationException;
use App\Models\Receipt;
use App\Models\User;
use App\Services\Receipts\Data\ReceiptDocument;
use App\Services\Receipts\ReceiptDocumentService;
use Illuminate\Support\Facades\DB;

/**
 * Corrects a receipt: voids it and issues a new one from the gifts as they
 * stand now. The new receipt has its own number and names the one it
 * replaces. The voided receipt stays on record.
 */
final class ReissueReceiptAction
{
    public function __construct(
        private readonly VoidReceiptAction $void,
        private readonly IssueReceiptAction $issue,
        private readonly ReceiptDocumentService $documents,
    ) {}

    /**
     * @param  DeliveryMethod|null  $deliveryMethod  Null keeps the delivery method of the receipt being replaced.
     *
     * @throws InvariantViolationException
     */
    public function handle(Receipt $receipt, string $reason, ?DeliveryMethod $deliveryMethod = null, ?User $issuedBy = null): Receipt
    {
        return DB::transaction(function () use ($receipt, $reason, $deliveryMethod, $issuedBy): Receipt {
            $voided = $this->void->handle($receipt, $reason);

            return $this->issue->handle(
                $this->document($voided),
                $deliveryMethod ?? $voided->delivery_method,
                $issuedBy,
                replaces: $voided,
            );
        });
    }

    /**
     * The same receipt, drawn again from the ledger.
     *
     * @throws InvariantViolationException
     */
    private function document(Receipt $receipt): ReceiptDocument
    {
        if ($receipt->type === ReceiptType::SingleGift) {
            $gift = $receipt->gifts()->first();

            if ($gift === null) {
                throw new InvariantViolationException("Receipt {$receipt->formattedNumber()} lists no gift to receipt again.");
            }

            return $this->documents->forGift($gift);
        }

        $year = $receipt->taxYear();

        if ($year === null) {
            throw new InvariantViolationException("Statement {$receipt->formattedNumber()} has no period to issue again.");
        }

        return match (true) {
            $receipt->household !== null => $this->documents->forHouseholdYear($receipt->household, $year, $receipt->currency),
            $receipt->constituent !== null => $this->documents->forConstituentYear($receipt->constituent, $year, $receipt->currency),
            default => throw new InvariantViolationException("Statement {$receipt->formattedNumber()} has no recipient."),
        };
    }
}
