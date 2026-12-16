<?php

declare(strict_types=1);

namespace DonorOS\AuthorizeNet\Enums;

/**
 * Which of Authorize.net's two systems an account belongs to. A sandbox
 * account moves no money, and its credentials work nowhere else.
 */
enum Environment: string
{
    case Sandbox = 'sandbox';
    case Production = 'production';

    /**
     * Where the API takes a request.
     */
    public function apiUrl(): string
    {
        return match ($this) {
            self::Sandbox => 'https://apitest.authorize.net/xml/v1/request.api',
            self::Production => 'https://api.authorize.net/xml/v1/request.api',
        };
    }

    /**
     * Where a notification is read back by its identifier.
     */
    public function notificationUrl(string $notificationId): string
    {
        $host = match ($this) {
            self::Sandbox => 'https://apitest.authorize.net',
            self::Production => 'https://api.authorize.net',
        };

        return "{$host}/rest/v1/notifications/".rawurlencode($notificationId);
    }

    /**
     * The hosted payment page, which is opened by posting a form token.
     */
    public function paymentPageUrl(): string
    {
        return match ($this) {
            self::Sandbox => 'https://test.authorize.net/payment/payment',
            self::Production => 'https://accept.authorize.net/payment/payment',
        };
    }
}
