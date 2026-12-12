<?php

declare(strict_types=1);

namespace App\Enums;

enum AddressType: string
{
    case Home = 'home';
    case Work = 'work';
    case Seasonal = 'seasonal';
    case Other = 'other';
}
