<?php

declare(strict_types=1);

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/**
 * How a payment gateway is connected: not at all, with test keys, or live.
 */
enum GatewayMode: string implements HasColor, HasLabel
{
    case NotConfigured = 'not_configured';
    case Test = 'test';
    case Live = 'live';

    public function getLabel(): string
    {
        return match ($this) {
            self::NotConfigured => 'Not configured',
            self::Test => 'Test mode',
            self::Live => 'Live mode',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::NotConfigured => 'gray',
            self::Test => 'warning',
            self::Live => 'success',
        };
    }

    public function isConfigured(): bool
    {
        return $this !== self::NotConfigured;
    }
}
