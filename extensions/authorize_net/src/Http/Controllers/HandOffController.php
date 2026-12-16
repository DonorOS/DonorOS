<?php

declare(strict_types=1);

namespace DonorOS\AuthorizeNet\Http\Controllers;

use App\Services\Money\MoneyService;
use App\Services\Organization\OrganizationSettingsService;
use DonorOS\AuthorizeNet\Data\Credentials;
use DonorOS\AuthorizeNet\Models\Checkout;
use DonorOS\AuthorizeNet\Services\Schedule;
use Illuminate\Http\Response;

/**
 * The page between a giving page and Authorize.net's payment page.
 *
 * Authorize.net's page is opened by posting a form token to it, and a
 * redirect cannot post. This page holds the form: one button, which sends
 * the donor on. It asks for nothing and records nothing.
 */
final class HandOffController
{
    public function __invoke(MoneyService $money, OrganizationSettingsService $settings, Credentials $credentials, Schedule $schedule, string $reference): Response
    {
        $checkout = Checkout::query()->where('reference', $reference)->first();
        $environment = $credentials->environment;
        $organization = $settings->current()->name;

        if ($checkout === null || $environment === null || ! $checkout->canBePaid()) {
            return response()->view('donoros-authorize-net::ended', [
                'organization' => $organization,
                'isPaid' => $checkout?->isCompleted() === true,
            ], 404);
        }

        // The form token opens a payment page, so the page that holds it is
        // kept out of every cache.
        return response()
            ->view('donoros-authorize-net::hand-off', [
                'organization' => $organization,
                'amount' => $money->format($checkout->amount_cents, $checkout->currency),
                'description' => $checkout->description,
                'repeats' => $checkout->frequency === null ? null : $schedule->phrase($checkout->frequency),
                'reference' => $checkout->reference,
                'token' => $checkout->form_token,
                'paymentPage' => $environment->paymentPageUrl(),
                'cancelUrl' => $checkout->cancel_url,
            ])
            ->header('Cache-Control', 'no-store, private')
            ->header('Referrer-Policy', 'no-referrer');
    }
}
