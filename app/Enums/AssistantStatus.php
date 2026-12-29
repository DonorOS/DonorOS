<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Where a conversation with the assistant stands: waiting for the person,
 * with a step of an answer still to do, holding a draft for the person to
 * approve, or stopped by something that can be tried again.
 */
enum AssistantStatus: string
{
    case Ready = 'ready';
    case Working = 'working';
    case AwaitingApproval = 'awaiting_approval';
    case Stalled = 'stalled';
}
