<?php

declare(strict_types=1);

namespace App\Enums;

enum CustomFieldEntity: string
{
    case Constituent = 'constituent';
    case Household = 'household';
    case Gift = 'gift';
}
