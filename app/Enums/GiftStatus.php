<?php

declare(strict_types=1);

namespace App\Enums;

enum GiftStatus: string
{
    case Draft = 'draft';
    case Posted = 'posted';
}
