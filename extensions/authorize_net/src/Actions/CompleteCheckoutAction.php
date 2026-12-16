<?php

declare(strict_types=1);

namespace DonorOS\AuthorizeNet\Actions;

use DonorOS\AuthorizeNet\Models\Checkout;
use Illuminate\Support\Facades\DB;

/**
 * Marks a checkout paid, and lets go of what was held for the payment: the
 * donor's details and the form token.
 *
 * It is called while the payment's event is being applied, inside that
 * transaction. If the gift is not recorded, this is undone with it, and the
 * details are still there when the event is worked again.
 */
final class CompleteCheckoutAction
{
    public function handle(Checkout $checkout, string $transactionId): Checkout
    {
        return DB::transaction(function () use ($checkout, $transactionId): Checkout {
            $checkout = Checkout::query()->whereKey($checkout->getKey())->lockForUpdate()->firstOrFail();

            if ($checkout->isCompleted()) {
                return $checkout;
            }

            $checkout->forceFill([
                'transaction_id' => $transactionId,
                'donor' => null,
                'form_token' => null,
                'token_expires_at' => null,
                'completed_at' => now(),
            ])->save();

            return $checkout;
        });
    }
}
