<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\Payments\ReceiveWebhookAction;
use App\Exceptions\GatewayUnavailableException;
use App\Exceptions\InvalidWebhookException;
use App\Services\Payments\PaymentGatewayManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Receives a payment gateway's events.
 *
 * The answer tells the gateway what to do next. A signature that does not
 * verify is refused. An event that is recorded is acknowledged, whether it
 * changed anything or not, and one that failed in a way a later delivery
 * may get past is answered with an error so that the gateway sends it
 * again.
 */
final class PaymentWebhookController extends Controller
{
    public function __invoke(Request $request, string $provider, PaymentGatewayManager $gateways, ReceiveWebhookAction $receive): JsonResponse
    {
        $gateway = $gateways->find($provider);

        abort_if($gateway === null, 404);

        try {
            $result = $receive->handle($gateway, $request->getContent(), $request->header($gateway->signatureHeader()));
        } catch (InvalidWebhookException) {
            return response()->json(['message' => 'The webhook signature could not be verified.'], 400);
        } catch (GatewayUnavailableException) {
            return response()->json(['message' => 'Webhooks are not configured yet.'], 503);
        }

        if ($result->shouldRetry) {
            return response()->json(['message' => 'The event was received and could not be processed yet.'], 500);
        }

        return response()->json([
            'received' => true,
            'status' => $result->event->status->value,
            'duplicate' => $result->wasDuplicate,
        ]);
    }
}
