<?php

declare(strict_types=1);

namespace DonorOS\AuthorizeNet\Testing;

use DonorOS\AuthorizeNet\Services\SignatureVerifier;

/**
 * Builds the notifications Authorize.net posts to a webhook, for tests.
 *
 * A notification says what happened and names what it happened to. The
 * amount in it is a JSON number, which the driver never reads.
 */
final class AuthorizeNetEvents
{
    /**
     * A notification about a transaction, such as a payment or a refund.
     *
     * @param  array<string, mixed>  $payload  What to add to the payload, or change in it.
     * @return array<string, mixed>
     */
    public static function payment(string $type, string $transactionId, array $payload = [], string $notificationId = 'd0b90b4b-6d5c-4c3e-9b1a-0d2f4d5e6a70'): array
    {
        return [
            'notificationId' => $notificationId,
            'eventType' => $type,
            'eventDate' => '2026-12-16T15:04:05.1234567Z',
            'webhookId' => 'f0e1d2c3-b4a5-4697-8879-6a5b4c3d2e1f',
            'payload' => [
                'responseCode' => 1,
                'authCode' => 'LZ6I19',
                'avsResponse' => 'Y',
                'authAmount' => 45.0,
                'entityName' => 'transaction',
                'id' => $transactionId,
                ...$payload,
            ],
        ];
    }

    /**
     * A notification about a subscription, such as one that was suspended.
     *
     * @param  array<string, mixed>  $payload  What to add to the payload, or change in it.
     * @return array<string, mixed>
     */
    public static function subscription(string $type, string $subscriptionId, array $payload = [], string $notificationId = '35e4c150-1d64-40b3-ba52-9356ebecd3c7'): array
    {
        return [
            'notificationId' => $notificationId,
            'eventType' => $type,
            'eventDate' => '2027-02-16T10:18:27.434Z',
            'webhookId' => 'f0e1d2c3-b4a5-4697-8879-6a5b4c3d2e1f',
            'payload' => [
                'entityName' => 'subscription',
                'id' => $subscriptionId,
                'name' => 'Monthly gift to Riverbend Community Fund',
                'amount' => 45.0,
                'status' => 'active',
                'profile' => ['customerProfileId' => 5001, 'customerPaymentProfileId' => 6001],
                ...$payload,
            ],
        ];
    }

    /**
     * The body Authorize.net posts for a notification.
     *
     * @param  array<string, mixed>  $notification
     */
    public static function body(array $notification): string
    {
        return (string) json_encode($notification);
    }

    /**
     * The value of `X-ANET-Signature` for a body.
     */
    public static function signature(string $body, string $signatureKey = FakeAuthorizeNet::SIGNATURE_KEY): string
    {
        return (new SignatureVerifier)->sign($body, $signatureKey);
    }

    /**
     * The identifier DonorOS keeps a notification's event under.
     *
     * @param  array<string, mixed>  $notification
     */
    public static function eventId(array $notification): string
    {
        $payload = $notification['payload'] ?? null;
        $entityId = is_array($payload) && is_string($payload['id'] ?? null) ? $payload['id'] : null;
        $notificationId = is_string($notification['notificationId'] ?? null) ? $notification['notificationId'] : '';

        return $entityId === null ? $notificationId : "{$notificationId}:{$entityId}";
    }
}
