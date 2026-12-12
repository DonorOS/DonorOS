<?php

declare(strict_types=1);

namespace App\Enums;

enum HouseholdRole: string
{
    case Primary = 'primary';
    case Spouse = 'spouse';
    case Child = 'child';
    case Other = 'other';
}
