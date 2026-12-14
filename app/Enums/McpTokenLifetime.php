<?php

declare(strict_types=1);

namespace App\Enums;

use Carbon\CarbonImmutable;
use Filament\Support\Contracts\HasLabel;

/**
 * How long a personal access token lasts, as the person who makes it chooses.
 */
enum McpTokenLifetime: string implements HasLabel
{
    case Month = '30';
    case Quarter = '90';
    case Year = '365';

    public function getLabel(): string
    {
        return match ($this) {
            self::Month => '30 days',
            self::Quarter => '90 days',
            self::Year => '1 year',
        };
    }

    public function expiresAt(?CarbonImmutable $from = null): CarbonImmutable
    {
        return ($from ?? CarbonImmutable::now())->addDays((int) $this->value);
    }
}
