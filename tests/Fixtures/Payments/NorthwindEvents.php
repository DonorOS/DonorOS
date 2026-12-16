<?php

declare(strict_types=1);

namespace Tests\Fixtures\Payments;

use Tests\Fixtures\FakeGateway;

/**
 * The events Northwind Pay sends, as `FakeGateway` reads them. Each stands
 * for one notification of the gateway contract, and none is shaped like
 * another provider's.
 */
final class NorthwindEvents
{
    /**
     * 10 December 2026, 15:00 UTC.
     */
    public const string OCCURRED_AT = '2026-12-10T15:00:00Z';

    /**
     * The body Northwind Pay posts for an event.
     *
     * @param  array<string, mixed>  $data
     */
    public static function event(string $type, array $data, string $id = 'nwe_1', string $created = self::OCCURRED_AT): string
    {
        return (string) json_encode(['id' => $id, 'type' => $type, 'created' => $created, 'data' => $data]);
    }

    /**
     * A card payment of $75.00 from Grace Hopper.
     *
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    public static function payment(array $fields = []): array
    {
        return [
            'payment_id' => 'nwp_1',
            'amount_cents' => 7_500,
            'currency' => 'USD',
            'customer_id' => 'nwcus_1',
            'email' => 'grace@example.org',
            'name' => 'Grace Hopper',
            ...$fields,
        ];
    }

    /**
     * A charge of $30.00 for Grace Hopper's monthly subscription, with the
     * next due a month later.
     *
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    public static function installment(array $fields = []): array
    {
        return [
            'payment_id' => 'nwi_1',
            'subscription_id' => 'nws_1',
            'amount_cents' => 3_000,
            'currency' => 'USD',
            'customer_id' => 'nwcus_1',
            'email' => 'grace@example.org',
            'name' => 'Grace Hopper',
            'frequency' => 'monthly',
            'next_charge_on' => '2027-01-10',
            ...$fields,
        ];
    }

    /**
     * A first failed attempt at a charge of the subscription, to be tried
     * again three days later.
     *
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    public static function failedInstallment(array $fields = []): array
    {
        return [
            'payment_id' => 'nwi_2',
            'subscription_id' => 'nws_1',
            'attempt' => 1,
            'next_attempt_at' => '2027-01-13T15:00:00Z',
            ...$fields,
        ];
    }

    /**
     * The subscription as Northwind Pay now has it. A field left out says
     * nothing about that part.
     *
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    public static function subscription(array $fields = []): array
    {
        return ['subscription_id' => 'nws_1', ...$fields];
    }

    /**
     * A refund of the whole of payment nwp_1, stated as this return alone.
     *
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    public static function returned(array $fields = []): array
    {
        return [
            'return_id' => 'nwr_1',
            'payment_id' => 'nwp_1',
            'amount_cents' => 7_500,
            'is_running_total' => false,
            'currency' => 'USD',
            'reason' => 'refund',
            ...$fields,
        ];
    }

    /**
     * An event as a delivery: its body and the signature Northwind Pay
     * puts on it.
     *
     * @param  array<string, mixed>  $data
     */
    public static function delivery(string $type, array $data, string $id = 'nwe_1'): GatewayDelivery
    {
        $payload = self::event($type, $data, $id);

        return new GatewayDelivery(
            payload: $payload,
            signature: FakeGateway::sign($payload),
            eventId: $id,
            type: $type,
            paymentId: is_string($data['payment_id'] ?? null) ? $data['payment_id'] : null,
        );
    }
}
