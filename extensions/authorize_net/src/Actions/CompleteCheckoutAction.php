<?php

declare(strict_types=1);

namespace DonorOS\AuthorizeNet\Actions;

use DonorOS\AuthorizeNet\Data\StartedSubscription;
use DonorOS\AuthorizeNet\Models\Checkout;
use Illuminate\Support\Facades\DB;

/**
 * Marks a checkout paid, and lets go of what was held for the payment: the
 * donor's details and the form token. For a recurring gift it also keeps
 * which subscription at Authorize.net charges from here on.
 *
 * It is called while the payment's event is being applied, inside that
 * transaction. If the gift is not recorded, this is undone with it, and the
 * details are still there when the event is worked again.
 */
final class CompleteCheckoutAction
{
    public function handle(Checkout $checkout, string $transactionId, ?StartedSubscription $subscription = null): Checkout
    {
        return DB::transaction(function () use ($checkout, $transactionId, $subscription): Checkout {
            $checkout = Checkout::query()->whereKey($checkout->getKey())->lockForUpdate()->firstOrFail();

            if (! $checkout->isCompleted()) {
                $checkout->forceFill([
                    'transaction_id' => $transactionId,
                    'donor' => null,
                    'form_token' => null,
                    'token_expires_at' => null,
                    'completed_at' => now(),
                ]);
            }

            // A checkout has one subscription, and keeps the first it is given.
            if ($subscription !== null && $checkout->isRecurring() && $checkout->subscription_id === null) {
                $checkout->forceFill([
                    'customer_profile_id' => $subscription->customerProfileId,
                    'payment_profile_id' => $subscription->paymentProfileId,
                    'subscription_id' => $subscription->subscriptionId,
                    'subscription_starts_on' => $subscription->startsOn?->toDateString(),
                ]);
            }

            if ($checkout->isDirty()) {
                $checkout->save();
            }

            return $checkout;
        });
    }
}
