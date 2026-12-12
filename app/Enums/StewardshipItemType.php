<?php

declare(strict_types=1);

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * What an entry in the stewardship queue asks for.
 */
enum StewardshipItemType: string implements HasLabel
{
    case RecurringPlan = 'recurring_plan';
    case Task = 'task';

    public function getLabel(): string
    {
        return match ($this) {
            self::RecurringPlan => 'Recurring gift',
            self::Task => 'Task',
        };
    }
}
