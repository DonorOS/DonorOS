<?php

declare(strict_types=1);

namespace App\Actions\Payments\Data;

use App\Models\PaymentWebhookEvent;

/**
 * The record of an event after it was received, and what the gateway
 * should be told.
 */
final readonly class WebhookResult
{
    /**
     * @param  bool  $wasDuplicate  The event had been delivered before and was already dealt with.
     * @param  bool  $shouldRetry  Processing failed in a way another delivery may get past.
     */
    public function __construct(
        public PaymentWebhookEvent $event,
        public bool $wasDuplicate = false,
        public bool $shouldRetry = false,
    ) {}
}
