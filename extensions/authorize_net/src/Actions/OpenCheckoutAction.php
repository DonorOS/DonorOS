<?php

declare(strict_types=1);

namespace DonorOS\AuthorizeNet\Actions;

use App\Contracts\Payments\Data\CheckoutRequest;
use App\Exceptions\InvariantViolationException;
use Carbon\CarbonImmutable;
use DonorOS\AuthorizeNet\Models\Checkout;
use Illuminate\Support\Facades\DB;
use SensitiveParameter;

/**
 * Keeps a checkout once Authorize.net has given a form token for it: what
 * the donor chose, and what they said, until the payment is reported.
 */
final class OpenCheckoutAction
{
    /**
     * @param  string  $reference  The invoice number the form token was asked for under.
     *
     * @throws InvariantViolationException
     */
    public function handle(CheckoutRequest $request, string $reference, #[SensitiveParameter] string $formToken, CarbonImmutable $tokenExpiresAt): Checkout
    {
        if ($request->amountCents <= 0) {
            throw new InvariantViolationException('A gift is more than nothing. Choose an amount.');
        }

        if (preg_match('/^'.Checkout::REFERENCE_PATTERN.'$/', $reference) !== 1) {
            throw new InvariantViolationException('A checkout is kept under twenty lowercase letters and digits.');
        }

        return DB::transaction(fn (): Checkout => Checkout::create([
            'reference' => $reference,
            'amount_cents' => $request->amountCents,
            'currency' => mb_strtoupper($request->currency),
            'frequency' => $request->frequency,
            'fund_id' => $request->fund->id,
            'campaign_id' => $request->campaign?->id,
            'description' => mb_substr($request->description, 0, 255),
            'cancel_url' => $request->cancelUrl,
            'donor' => [
                Checkout::EMAIL => $request->donorEmail,
                ...$request->details->toMetadata(),
            ],
            'form_token' => $formToken,
            'token_expires_at' => $tokenExpiresAt,
        ]));
    }
}
