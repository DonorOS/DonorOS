<?php

declare(strict_types=1);

namespace App\Enums;

enum PledgeFrequency: string
{
    case OneTime = 'one_time';
    case Monthly = 'monthly';
    case Quarterly = 'quarterly';
    case Annual = 'annual';
    case Irregular = 'irregular';
}
