<?php

declare(strict_types=1);

namespace App\Enums;

enum GiftBatchStatus: string
{
    case Open = 'open';
    case Closed = 'closed';
    case Posted = 'posted';
}
