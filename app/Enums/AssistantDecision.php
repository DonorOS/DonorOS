<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * What became of a draft the assistant asked to save. A person saves or
 * declines it. One they would have saved is refused when a rule of DonorOS
 * no longer allows it.
 */
enum AssistantDecision: string
{
    case Pending = 'pending';
    case Saved = 'saved';
    case Declined = 'declined';
    case Refused = 'refused';
}
