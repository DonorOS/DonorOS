<?php

declare(strict_types=1);

namespace App\Enums;

enum RecurringPlanStatus: string
{
    case Active = 'active';
    case PastDue = 'past_due';
    case Paused = 'paused';
    case Canceled = 'canceled';
    case Failed = 'failed';
}
