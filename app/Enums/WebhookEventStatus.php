<?php

declare(strict_types=1);

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/**
 * Where an event from a payment gateway stands. Processed and skipped are
 * final: a second delivery of the event does nothing.
 */
enum WebhookEventStatus: string implements HasColor, HasLabel
{
    case Received = 'received';
    case Processed = 'processed';
    case Skipped = 'skipped';
    case Failed = 'failed';

    public function getLabel(): string
    {
        return match ($this) {
            self::Received => 'Received',
            self::Processed => 'Succeeded',
            self::Skipped => 'Skipped',
            self::Failed => 'Failed',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Received => 'gray',
            self::Processed => 'success',
            self::Skipped => 'gray',
            self::Failed => 'warning',
        };
    }

    /**
     * Whether the event has been dealt with and is not worked again.
     */
    public function isSettled(): bool
    {
        return $this === self::Processed || $this === self::Skipped;
    }
}
