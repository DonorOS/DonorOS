<?php

declare(strict_types=1);

namespace App\Actions\Payments;

use App\Actions\Gifts\Data\DesignationData;
use App\Actions\Gifts\Data\GiftData;
use App\Actions\Gifts\RecordGiftAction;
use App\Actions\Payments\Concerns\KeepsGatewayReferences;
use App\Actions\Payments\Data\WebhookOutcome;
use App\Contracts\Payments\Data\PaymentSucceeded;
use App\Exceptions\InvariantViolationException;
use App\Models\Gift;
use App\Services\Money\MoneyService;
use App\Services\Payments\GatewayDesignationService;
use Illuminate\Support\Facades\DB;

/**
 * Records and posts the gift for a one-time payment a gateway collected.
 *
 * The gift carries the gateway's identifier for the payment, and there is
 * one gift for each identifier: a payment that is reported again changes
 * nothing.
 */
final class RecordGatewayGiftAction
{
    use KeepsGatewayReferences;

    public function __construct(
        private readonly ResolveGatewayDonorAction $resolveDonor,
        private readonly GatewayDesignationService $designations,
        private readonly RecordGiftAction $record,
        private readonly ApplyGivingDetailsAction $giving,
        private readonly MoneyService $money,
    ) {}

    /**
     * @throws InvariantViolationException
     */
    public function handle(string $provider, PaymentSucceeded $payment): WebhookOutcome
    {
        return DB::transaction(function () use ($provider, $payment): WebhookOutcome {
            if ($payment->amountCents <= 0) {
                return WebhookOutcome::skipped('No payment was taken.');
            }

            $existing = Gift::query()
                ->where('processor', $provider)
                ->where('processor_payment_id', $payment->paymentId)
                ->orderBy('id')
                ->first();

            if ($existing !== null) {
                return WebhookOutcome::skipped("Already recorded as gift {$existing->id}.");
            }

            $donor = $this->resolveDonor->handle($provider, $payment->donor, $payment->details);
            $designation = $this->designations->for($payment->fundId, $payment->campaignId);

            $gift = $this->record->handle($this->giving->toGift(new GiftData(
                donor: $donor,
                giftDate: $payment->paidAt->toDateString(),
                amountCents: $payment->amountCents,
                paymentMethod: $payment->paymentMethod,
                designations: [new DesignationData($designation->fund, campaign: $designation->campaign)],
                currency: $payment->currency,
                processor: $provider,
                processorPaymentId: $payment->paymentId,
            ), $payment->details));

            $this->keepReferences($provider, $gift, $payment->references);

            return WebhookOutcome::processed(implode(' ', array_filter([
                "Recorded a {$this->money->format($gift->amount_cents, $gift->currency)} gift from {$donor->display_name} to {$designation->fund->name}.",
                ...$designation->notes,
                $this->giving->keepAddress($donor, $payment->details),
            ])));
        });
    }
}
