<?php

declare(strict_types=1);

namespace App\Enums;

enum TributeType: string
{
    case InHonorOf = 'in_honor_of';
    case InMemoryOf = 'in_memory_of';
}
