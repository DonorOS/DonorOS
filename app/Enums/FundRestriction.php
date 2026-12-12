<?php

declare(strict_types=1);

namespace App\Enums;

enum FundRestriction: string
{
    case Unrestricted = 'unrestricted';
    case Restricted = 'restricted';
}
