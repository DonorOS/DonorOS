<?php

declare(strict_types=1);

namespace Tests\Fixtures;

/**
 * Stripe events as Stripe sends them, trimmed to the fields DonorOS reads.
 * Each builder gives a plausible object and takes the fields a test cares
 * about. Every event is dated 10 December 2026 unless told otherwise.
 */
final class StripeEvents
{
    public const string SECRET = 'whsec_test_donoros';

    /**
     * 10 December 2026, 15:00 UTC.
     */
    public const int OCCURRED_AT = 1_796_914_800;

    /**
     * @param  array<string, mixed>  $object
     * @return array<string, mixed>
     */
    public static function event(string $type, array $object, string $id = 'evt_1', int $created = self::OCCURRED_AT): array
    {
        return [
            'id' => $id,
            'object' => 'event',
            'api_version' => '2026-11-18.endive',
            'created' => $created,
            'livemode' => false,
            'type' => $type,
            'data' => ['object' => $object],
        ];
    }

    /**
     * The signature header Stripe sends with a body, signed just now.
     */
    public static function signature(string $payload, string $secret = self::SECRET, ?int $timestamp = null): string
    {
        $timestamp ??= time();

        return "t={$timestamp},v1=".hash_hmac('sha256', "{$timestamp}.{$payload}", $secret);
    }

    /**
     * A Checkout session for a one-time payment of $50.00, paid. It takes a
     * card and nothing else.
     *
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    public static function checkoutSession(array $fields = []): array
    {
        return [
            'id' => 'cs_test_1',
            'object' => 'checkout.session',
            'mode' => 'payment',
            'payment_status' => 'paid',
            'status' => 'complete',
            'payment_intent' => 'pi_1',
            'subscription' => null,
            'invoice' => null,
            'amount_total' => 5_000,
            'currency' => 'usd',
            'customer' => 'cus_1',
            'customer_email' => null,
            'customer_details' => ['email' => 'Ada@Example.org', 'name' => 'Ada Lovelace'],
            'payment_method_types' => ['card'],
            'metadata' => [],
            ...$fields,
        ];
    }

    /**
     * A payment intent for $50.00 that succeeded, settled by charge ch_1.
     *
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    public static function paymentIntent(array $fields = []): array
    {
        return [
            'id' => 'pi_1',
            'object' => 'payment_intent',
            'status' => 'succeeded',
            'amount' => 5_000,
            'amount_received' => 5_000,
            'currency' => 'usd',
            'customer' => null,
            'latest_charge' => 'ch_1',
            'receipt_email' => null,
            'payment_method_types' => ['card'],
            'metadata' => [],
            ...$fields,
        ];
    }

    /**
     * A card charge of $50.00 for payment intent pi_1.
     *
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    public static function charge(array $fields = []): array
    {
        return [
            'id' => 'ch_1',
            'object' => 'charge',
            'amount' => 5_000,
            'amount_refunded' => 0,
            'refunded' => false,
            'currency' => 'usd',
            'payment_intent' => 'pi_1',
            'billing_details' => ['email' => 'ada@example.org', 'name' => 'Ada Lovelace'],
            'payment_method_details' => ['type' => 'card'],
            'metadata' => [],
            ...$fields,
        ];
    }

    /**
     * A paid invoice of $25.00 for one month of subscription sub_1, which
     * takes a card and nothing else.
     *
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    public static function invoice(array $fields = []): array
    {
        return [
            'id' => 'in_1',
            'object' => 'invoice',
            'status' => 'paid',
            'billing_reason' => 'subscription_cycle',
            'amount_paid' => 2_500,
            'currency' => 'usd',
            'customer' => 'cus_1',
            'customer_email' => 'ada@example.org',
            'customer_name' => 'Ada Lovelace',
            'attempt_count' => 1,
            'next_payment_attempt' => null,
            'status_transitions' => ['paid_at' => self::OCCURRED_AT],
            'parent' => [
                'type' => 'subscription_details',
                'subscription_details' => ['subscription' => 'sub_1', 'metadata' => []],
            ],
            'payment_settings' => ['payment_method_types' => ['card']],
            'lines' => [
                'object' => 'list',
                'data' => [[
                    'id' => 'il_1',
                    'amount' => 2_500,
                    // 10 December 2026 to 10 January 2027.
                    'period' => ['start' => self::OCCURRED_AT, 'end' => self::OCCURRED_AT + 31 * 86_400],
                ]],
            ],
            'metadata' => [],
            ...$fields,
        ];
    }

    /**
     * Subscription sub_1: $25.00 a month, active.
     *
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    public static function subscription(array $fields = []): array
    {
        return [
            'id' => 'sub_1',
            'object' => 'subscription',
            'status' => 'active',
            'customer' => 'cus_1',
            'currency' => 'usd',
            'pause_collection' => null,
            'cancel_at_period_end' => false,
            'canceled_at' => null,
            'ended_at' => null,
            'items' => [
                'object' => 'list',
                'data' => [[
                    'id' => 'si_1',
                    'quantity' => 1,
                    'current_period_end' => self::OCCURRED_AT + 31 * 86_400,
                    'price' => [
                        'id' => 'price_1',
                        'unit_amount' => 2_500,
                        'recurring' => ['interval' => 'month', 'interval_count' => 1],
                    ],
                ]],
            ],
            'metadata' => [],
            ...$fields,
        ];
    }

    /**
     * Payment method pm_1: a card that expires in March 2027.
     *
     * @param  array<string, mixed>  $card
     * @return array<string, mixed>
     */
    public static function cardPaymentMethod(array $card = []): array
    {
        return [
            'id' => 'pm_1',
            'object' => 'payment_method',
            'type' => 'card',
            'customer' => 'cus_1',
            'card' => ['brand' => 'visa', 'last4' => '4242', 'exp_month' => 3, 'exp_year' => 2027, ...$card],
        ];
    }

    /**
     * Payment intent pi_1 after its card was refused, as Stripe lists it
     * among the payments of invoice in_1.
     *
     * @param  array<string, mixed>  $error  Fields of the payment's last error.
     * @return array<string, mixed>
     */
    public static function failedInvoicePayment(array $error = []): array
    {
        return [
            'id' => 'inpay_1',
            'object' => 'invoice_payment',
            'invoice' => 'in_1',
            'status' => 'open',
            'payment' => [
                'type' => 'payment_intent',
                'payment_intent' => self::paymentIntent([
                    'status' => 'requires_payment_method',
                    'amount_received' => 0,
                    'latest_charge' => 'ch_1',
                    'last_payment_error' => [
                        'type' => 'card_error',
                        'code' => 'card_declined',
                        'decline_code' => 'insufficient_funds',
                        'message' => 'Your card ending in 4242 has insufficient funds.',
                        ...$error,
                    ],
                ]),
            ],
        ];
    }

    /**
     * A dispute over charge ch_1 for its full $50.00.
     *
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    public static function dispute(array $fields = []): array
    {
        return [
            'id' => 'dp_1',
            'object' => 'dispute',
            'amount' => 5_000,
            'currency' => 'usd',
            'charge' => 'ch_1',
            'payment_intent' => 'pi_1',
            'status' => 'lost',
            ...$fields,
        ];
    }
}
