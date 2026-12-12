<?php

declare(strict_types=1);

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

enum RecurringPlanStatus: string implements HasColor, HasLabel
{
    case Active = 'active';
    case PastDue = 'past_due';
    case Paused = 'paused';
    case Canceled = 'canceled';
    case Failed = 'failed';

    public function getLabel(): string
    {
        return match ($this) {
            self::Active => 'Active',
            self::PastDue => 'Past due',
            self::Paused => 'Paused',
            self::Canceled => 'Canceled',
            self::Failed => 'Failed',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Active => 'success',
            self::PastDue => 'warning',
            self::Paused => 'gray',
            self::Canceled => 'gray',
            self::Failed => 'danger',
        };
    }
}
