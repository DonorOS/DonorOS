<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\Payments\ReceiveWebhookAction;
use App\Enums\WebhookEventStatus;
use App\Services\Money\MoneyService;
use App\Services\Organization\OrganizationSettingsService;
use App\Services\Payments\DemoPaymentGateway;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;

/**
 * The page a public demo shows where a payment provider's hosted checkout
 * would be. It asks for no card and takes no payment. Completing it hands
 * the demo gateway's event to `ReceiveWebhookAction`, so the gift reaches
 * the ledger as any gateway's does.
 *
 * Its routes exist only while demo mode is on.
 */
final class DemoCheckoutController extends Controller
{
    public function __construct(
        private readonly DemoPaymentGateway $gateway,
        private readonly OrganizationSettingsService $settings,
    ) {}

    public function show(MoneyService $money, string $session): Response
    {
        $checkout = $this->gateway->pendingCheckout($session);

        if ($checkout === null) {
            return $this->expired();
        }

        return response()->view('public.demo.checkout', [
            'checkout' => $checkout,
            'organization' => $this->settings->current()->name,
            'amount' => $money->format($checkout->amountCents, $checkout->currency),
        ]);
    }

    public function store(ReceiveWebhookAction $receive, string $session): Response|RedirectResponse
    {
        $checkout = $this->gateway->pendingCheckout($session);

        if ($checkout === null) {
            return $this->expired();
        }

        $event = $this->gateway->completionEvent($checkout);
        $result = $receive->handle($this->gateway, $event['payload'], $event['signature']);

        // A rule refused the gift. The event is kept as failed, with the
        // rule's words, where staff see any gateway's: in Settings.
        if ($result->event->status === WebhookEventStatus::Failed) {
            return redirect()->route('demo.checkout.show', ['session' => $checkout->id])->with('demo_checkout_refused', true);
        }

        return redirect()->to($checkout->successUrl);
    }

    private function expired(): Response
    {
        return response()->view('public.demo.checkout-expired', [
            'organization' => $this->settings->current()->name,
        ], 404);
    }
}
