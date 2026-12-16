<?php

declare(strict_types=1);

namespace App\Actions\Payments;

use App\Actions\Gifts\Data\DesignationData;
use App\Actions\Gifts\Data\GiftData;
use App\Actions\Gifts\RecordGiftAction;
use App\Actions\Payments\Concerns\KeepsGatewayReferences;
use App\Actions\Payments\Data\WebhookOutcome;
use App\Contracts\Payments\Data\InstallmentPaid;
use App\Enums\PaymentMethod;
use App\Enums\RecurringPlanStatus;
use App\Events\RecurringPlanCreated;
use App\Exceptions\InvariantViolationException;
use App\Models\Gift;
use App\Models\RecurringPlan;
use App\Services\Events\DomainEventDispatcher;
use App\Services\Money\MoneyService;
use App\Services\Payments\GatewayDesignationService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Records and posts one paid charge of a subscription as a gift of its
 * recurring plan.
 *
 * The first charge creates the plan, with the donor, fund, and campaign the
 * subscription names. Every later charge follows the plan, and a payment
 * that succeeds clears a failure the plan was carrying. A plan whose fund
 * has since been archived gives to the default fund, and the summary says
 * so. There is one gift for each charge, however often it is reported.
 */
final class RecordInstallmentAction
{
    use KeepsGatewayReferences;

    public function __construct(
        private readonly ResolveGatewayDonorAction $resolveDonor,
        private readonly GatewayDesignationService $designations,
        private readonly RecordGiftAction $record,
        private readonly ApplyGivingDetailsAction $giving,
        private readonly MoneyService $money,
        private readonly DomainEventDispatcher $events,
    ) {}

    /**
     * @throws InvariantViolationException
     */
    public function handle(string $provider, InstallmentPaid $installment): WebhookOutcome
    {
        return DB::transaction(function () use ($provider, $installment): WebhookOutcome {
            $existing = Gift::query()
                ->where('processor', $provider)
                ->where('processor_payment_id', $installment->paymentId)
                ->orderBy('id')
                ->first();

            if ($existing !== null) {
                return WebhookOutcome::skipped("Already recorded as gift {$existing->id}.");
            }

            $notes = [];
            $plan = RecurringPlan::query()
                ->where('processor', $provider)
                ->where('processor_subscription_id', $installment->subscriptionId)
                ->lockForUpdate()
                ->first();

            if ($plan === null) {
                $designation = $this->designations->for($installment->fundId, $installment->campaignId);
                $notes = $designation->notes;

                $donor = $this->resolveDonor->handle($provider, $installment->donor, $installment->details);
                $notes[] = $this->giving->keepAddress($donor, $installment->details);

                $method = $installment->paymentMethod ?? PaymentMethod::Card;
                $plan = RecurringPlan::create([
                    'constituent_id' => $donor->id,
                    'fund_id' => $designation->fund->id,
                    'campaign_id' => $designation->campaign?->id,
                    'giving_page_id' => $this->giving->page($installment->details)?->id,
                    'amount_cents' => $installment->amountCents,
                    'currency' => $installment->currency,
                    'frequency' => $installment->frequency,
                    'status' => RecurringPlanStatus::Active,
                    'payment_method' => $method,
                    'payment_method_expires_on' => $this->expiry($method, $installment->paymentMethodExpiresOn, null),
                    'processor' => $provider,
                    'processor_subscription_id' => $installment->subscriptionId,
                    'started_on' => $installment->paidAt->toDateString(),
                    'next_charge_on' => $installment->nextChargeOn?->toDateString(),
                ]);

                $this->events->raise(RecurringPlanCreated::from($plan));
            } else {
                $method = $installment->paymentMethod ?? $plan->payment_method;
                $plan->forceFill([
                    'status' => $plan->status === RecurringPlanStatus::Canceled ? $plan->status : RecurringPlanStatus::Active,
                    'payment_method' => $method,
                    'payment_method_expires_on' => $this->expiry($method, $installment->paymentMethodExpiresOn, $plan->payment_method_expires_on),
                    'next_charge_on' => $installment->nextChargeOn?->toDateString() ?? $plan->next_charge_on?->toDateString(),
                    'failure_count' => 0,
                    'last_failed_at' => null,
                    'last_failure_reason' => null,
                ])->save();
            }

            $fund = $plan->fund;
            $campaign = $plan->campaign?->isArchived() === false ? $plan->campaign : null;

            if ($fund === null || $fund->isArchived()) {
                $fund = $this->designations->for(null, null)->fund;
                $notes[] = 'The plan names no fund that is in use, so the default fund was used.';
            }

            $gift = $this->record->handle($this->giving->toGift(new GiftData(
                donor: $plan->constituent,
                giftDate: $installment->paidAt->toDateString(),
                amountCents: $installment->amountCents,
                paymentMethod: $plan->payment_method,
                designations: [new DesignationData($fund, campaign: $campaign)],
                currency: $installment->currency,
                processor: $provider,
                processorPaymentId: $installment->paymentId,
                recurringPlan: $plan,
                givingPage: $plan->givingPage,
            ), $installment->details));

            $this->keepReferences($provider, $gift, $installment->references);

            return WebhookOutcome::processed(implode(' ', [
                "Recorded a {$this->money->format($gift->amount_cents, $gift->currency)} ".mb_strtolower($plan->frequency->getLabel())." gift from {$plan->constituent->display_name} to {$fund->name}.",
                ...array_filter($notes),
            ]));
        });
    }

    /**
     * The day the plan's card is good through: the last day of the month the
     * gateway reported, or what the plan has when it reported none. Only a
     * card has one, so a charge paid another way clears it.
     */
    private function expiry(PaymentMethod $method, ?CarbonImmutable $reported, ?CarbonImmutable $onFile): ?string
    {
        if ($method !== PaymentMethod::Card) {
            return null;
        }

        return ($reported?->endOfMonth() ?? $onFile)?->toDateString();
    }
}
