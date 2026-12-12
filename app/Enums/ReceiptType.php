<?php

declare(strict_types=1);

namespace App\Enums;

enum ReceiptType: string
{
    case SingleGift = 'single_gift';
    case AnnualStatement = 'annual_statement';
}
