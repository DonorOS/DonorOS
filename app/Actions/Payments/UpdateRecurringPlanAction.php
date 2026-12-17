<?php

declare(strict_types=1);

namespace App\Actions\Payments;

use App\Actions\Payments\Data\WebhookOutcome;
use App\Contracts\Payments\Data\InstallmentFailed;
use App\Contracts\Payments\Data\SubscriptionChanged;
use App\Enums\PaymentMethod;
use App\Enums\RecurringPlanStatus;
use App\Events\RecurringPlanCanceled;
use App\Events\RecurringPlanPaymentFailed;
use App\Models\Gift;
use App\Models\RecurringPlan;
use App\Services\Events\DomainEventDispatcher;
use Illuminate\Support\Facades\DB;

/**
 * Keeps a recurring plan in step with its subscription at the gateway.
 *
 * A charge that fails marks the plan past due while the gateway will try
 * again, and failed once it has given up, which is what puts the donor in
 * the stewardship queue. A subscription that changes brings its status,
 * amount, and schedule with it.
 *
 * A gateway does not promise the order of its events. A failure that
 * arrives after its charge was paid, and anything that arrives after the
 * plan was canceled, changes nothing.
 */
final class UpdateRecurringPlanAction
{
    /**
     * The most characters of a driver's reason that are kept.
     */
    private const int REASON_LENGTH = 120;

    /**
     * How many digits make a reason one that is not kept.
     */
    private const int REASON_DIGITS = 8;

    public function __construct(
        private readonly DomainEventDispatcher $events,
    ) {}

    public function flagFailure(string $provider, InstallmentFailed $failure): WebhookOutcome
    {
        return DB::transaction(function () use ($provider, $failure): WebhookOutcome {
            $plan = $this->plan($provider, $failure->subscriptionId);

            if ($plan === null) {
                return WebhookOutcome::skipped('No recurring plan is on record for this subscription.');
            }

            if ($plan->status === RecurringPlanStatus::Canceled) {
                return WebhookOutcome::skipped('The plan is already canceled.');
            }

            // Events can arrive out of order. A charge that failed and was
            // then paid on a later attempt is not a failure any more.
            $paid = Gift::query()
                ->where('processor', $provider)
                ->where('processor_payment_id', $failure->paymentId)
                ->exists();

            if ($paid) {
                return WebhookOutcome::skipped('This charge has since been paid.');
            }

            $willRetry = $failure->nextAttemptAt !== null;

            $plan->forceFill([
                'status' => $willRetry ? RecurringPlanStatus::PastDue : RecurringPlanStatus::Failed,
                'failure_count' => $failure->attemptCount,
                'last_failed_at' => $failure->failedAt,
                'last_failure_reason' => $this->describe($failure),
            ])->save();

            $this->events->raise(RecurringPlanPaymentFailed::from($plan, $willRetry));

            return WebhookOutcome::processed($willRetry
                ? "A payment from {$plan->constituent->display_name} failed. The plan is past due."
                : "A payment from {$plan->constituent->display_name} failed, and no further attempt is scheduled for that payment.");
        });
    }

    public function sync(string $provider, SubscriptionChanged $subscription): WebhookOutcome
    {
        return DB::transaction(function () use ($provider, $subscription): WebhookOutcome {
            $plan = $this->plan($provider, $subscription->subscriptionId);

            if ($plan === null) {
                return WebhookOutcome::skipped('No recurring plan is on record for this subscription yet. It is created with its first payment.');
            }

            // A subscription that has ended does not start again, so a late
            // event about it is not allowed to reopen the plan.
            if ($plan->status === RecurringPlanStatus::Canceled) {
                return WebhookOutcome::skipped('The plan is already canceled.');
            }

            $status = $this->nextStatus($plan, $subscription->status);

            $plan->forceFill([
                'status' => $status,
                'amount_cents' => $subscription->amountCents !== null && $subscription->amountCents > 0
                    ? $subscription->amountCents
                    : $plan->amount_cents,
                'frequency' => $subscription->frequency ?? $plan->frequency,
            ]);

            if ($status === RecurringPlanStatus::Canceled) {
                $plan->forceFill([
                    'next_charge_on' => null,
                    'canceled_at' => $plan->canceled_at ?? $subscription->canceledAt ?? now(),
                ]);
            } elseif ($subscription->nextChargeOn !== null) {
                $plan->forceFill(['next_charge_on' => $subscription->nextChargeOn->toDateString()]);
            }

            if ($status === RecurringPlanStatus::Active) {
                $plan->forceFill(['failure_count' => 0, 'last_failed_at' => null, 'last_failure_reason' => null]);
            }

            if ($subscription->paymentMethodExpiresOn !== null && $plan->payment_method === PaymentMethod::Card) {
                $plan->forceFill(['payment_method_expires_on' => $subscription->paymentMethodExpiresOn->endOfMonth()->toDateString()]);
            }

            if (! $plan->isDirty()) {
                return WebhookOutcome::skipped('The plan is already up to date.');
            }

            $plan->save();

            if ($status === RecurringPlanStatus::Canceled) {
                $this->events->raise(RecurringPlanCanceled::from($plan));
            }

            return WebhookOutcome::processed(
                "Updated {$plan->constituent->display_name}'s recurring plan: ".mb_strtolower($status->getLabel()).'.',
            );
        });
    }

    /**
     * Why the charge failed, when the driver says, and what the gateway
     * does next.
     */
    private function describe(InstallmentFailed $failure): string
    {
        $next = $failure->nextAttemptAt === null
            ? 'No further attempts are scheduled'
            : 'Next attempt on '.$failure->nextAttemptAt->format('M j, Y');
        $reason = $this->reason($failure->reason);

        return $reason === null ? $next : "{$reason}. {$next}";
    }

    /**
     * A driver's reason as it is kept: one line, without the full stop a
     * sentence ends with. A reason that holds enough digits to be an account
     * number is not kept at all, whatever the driver meant by it.
     */
    private function reason(?string $reason): ?string
    {
        $reason = rtrim(trim((string) preg_replace('/[\p{C}\s]+/u', ' ', (string) $reason)), '. ');

        if ($reason === '' || preg_match_all('/\d/', $reason) >= self::REASON_DIGITS) {
            return null;
        }

        return rtrim(mb_substr($reason, 0, self::REASON_LENGTH));
    }

    /**
     * A plan whose payment failed with no further attempt stays failed while
     * the gateway only reports it past due: the stronger warning is kept.
     */
    private function nextStatus(RecurringPlan $plan, ?RecurringPlanStatus $reported): RecurringPlanStatus
    {
        if ($reported === null) {
            return $plan->status;
        }

        return $plan->status === RecurringPlanStatus::Failed && $reported === RecurringPlanStatus::PastDue
            ? RecurringPlanStatus::Failed
            : $reported;
    }

    private function plan(string $provider, string $subscriptionId): ?RecurringPlan
    {
        return RecurringPlan::query()
            ->where('processor', $provider)
            ->where('processor_subscription_id', $subscriptionId)
            ->lockForUpdate()
            ->first();
    }
}
