<?php

declare(strict_types=1);

namespace App\Enums;

enum AffiliationRole: string
{
    case BoardMember = 'board_member';
    case Employee = 'employee';
    case DafAdvisor = 'daf_advisor';
    case Owner = 'owner';
    case Other = 'other';
}
