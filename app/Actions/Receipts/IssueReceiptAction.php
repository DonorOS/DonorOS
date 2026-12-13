<?php

declare(strict_types=1);

namespace App\Actions\Receipts;

use App\Enums\DeliveryMethod;
use App\Enums\ReceiptType;
use App\Events\ReceiptIssued;
use App\Exceptions\InvariantViolationException;
use App\Models\Gift;
use App\Models\OrganizationSetting;
use App\Models\Receipt;
use App\Models\ReceiptRun;
use App\Models\User;
use App\Services\Events\DomainEventDispatcher;
use App\Services\Receipts\Data\ReceiptDocument;
use App\Services\Receipts\NumberSequenceService;
use App\Services\Receipts\ReceiptRenderService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Issues a numbered receipt or annual statement.
 *
 * The document is rendered here, once, from a snapshot of everything it
 * shows: the recipient and their address, the organization's legal name and
 * EIN, each line, the totals, and the tax wording. The snapshot and the
 * rendered page are stored with the receipt, so a later change to the donor,
 * the organization, or a gift never alters what was issued.
 *
 * A gift has one single-gift receipt in force, and a recipient has one
 * statement in force for a year. A correction voids the receipt and issues
 * another, through `ReissueReceiptAction`.
 */
final class IssueReceiptAction
{
    public function __construct(
        private readonly NumberSequenceService $sequences,
        private readonly ReceiptRenderService $renderer,
        private readonly DomainEventDispatcher $events,
    ) {}

    /**
     * @param  Receipt|null  $replaces  The voided receipt this one corrects.
     * @param  ReceiptRun|null  $run  The bulk run issuing it.
     *
     * @throws InvariantViolationException
     */
    public function handle(
        ReceiptDocument $document,
        DeliveryMethod $deliveryMethod,
        ?User $issuedBy = null,
        ?Receipt $replaces = null,
        ?ReceiptRun $run = null,
    ): Receipt {
        if ($document->giftIds === []) {
            throw new InvariantViolationException('There are no gifts to receipt.');
        }

        return DB::transaction(function () use ($document, $deliveryMethod, $issuedBy, $replaces, $run): Receipt {
            $organization = OrganizationSetting::query()->find(OrganizationSetting::SINGLETON_ID);

            if (! $organization instanceof OrganizationSetting || ! $organization->isReadyForReceipts()) {
                throw new InvariantViolationException(
                    'Add the organization\'s legal name and EIN in Settings before issuing receipts.',
                );
            }

            if ($replaces !== null && ! $replaces->isVoided()) {
                throw new InvariantViolationException("Receipt {$replaces->formattedNumber()} must be voided before it is replaced.");
            }

            // Holding the gifts keeps two requests from receipting the same gift at once.
            Gift::query()->whereKey($document->giftIds)->lockForUpdate()->get(['id']);

            $this->assertNotAlreadyIssued($document);

            $number = $this->sequences->next(NumberSequenceService::RECEIPT);
            $issuedAt = CarbonImmutable::now();
            $snapshot = $this->renderer->snapshot($document, $organization, $number, $issuedAt, $replaces?->receipt_number);

            $receipt = Receipt::create([
                'receipt_number' => $number,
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
                'snapshot' => $snapshot,
                'body_html' => $this->renderer->html($snapshot),
                'issued_at' => $issuedAt,
                'issued_by' => $issuedBy?->id,
                'replaces_receipt_id' => $replaces?->id,
                'receipt_run_id' => $run?->id,
            ]);

            $receipt->gifts()->attach($document->giftIds);

            $this->events->raise(ReceiptIssued::from($receipt, $document->giftIds));

            return $receipt;
        });
    }

    /**
     * @throws InvariantViolationException
     */
    private function assertNotAlreadyIssued(ReceiptDocument $document): void
    {
        $inForce = Receipt::query()->whereNull('voided_at')->where('type', $document->type);

        if ($document->type === ReceiptType::SingleGift) {
            $existing = $inForce
                ->whereHas('gifts', fn (Builder $gifts) => $gifts->whereKey($document->giftIds))
                ->first();

            if ($existing !== null) {
                throw new InvariantViolationException(
                    "This gift already has receipt {$existing->formattedNumber()}. Void that receipt to issue another.",
                );
            }

            return;
        }

        $existing = $inForce
            ->where('period_start', $document->periodStart)
            ->where('period_end', $document->periodEnd)
            ->when(
                $document->householdId !== null,
                fn (Builder $receipts) => $receipts->where('household_id', $document->householdId),
                fn (Builder $receipts) => $receipts->where('constituent_id', $document->constituentId),
            )
            ->first();

        if ($existing !== null) {
            throw new InvariantViolationException(
                "A statement for this period was already issued as {$existing->formattedNumber()}. Void it to issue another.",
            );
        }
    }
}
