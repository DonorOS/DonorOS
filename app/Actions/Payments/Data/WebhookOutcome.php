<?php

declare(strict_types=1);

namespace App\Actions\Payments\Data;

use App\Enums\WebhookEventStatus;

/**
 * What an event came to: something was recorded, or there was nothing to
 * do, and a sentence saying which.
 */
final readonly class WebhookOutcome
{
    private function __construct(
        public WebhookEventStatus $status,
        public string $summary,
    ) {}

    public static function processed(string $summary): self
    {
        return new self(WebhookEventStatus::Processed, $summary);
    }

    public static function skipped(string $summary): self
    {
        return new self(WebhookEventStatus::Skipped, $summary);
    }
}
