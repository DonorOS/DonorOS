<?php

declare(strict_types=1);

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

enum AffiliationRole: string implements HasLabel
{
    case BoardMember = 'board_member';
    case Employee = 'employee';
    case DafAdvisor = 'daf_advisor';
    case Owner = 'owner';
    case Contact = 'contact';
    case Other = 'other';

    public function getLabel(): string
    {
        return match ($this) {
            self::BoardMember => 'Board member',
            self::Employee => 'Employee',
            self::DafAdvisor => 'DAF advisor',
            self::Owner => 'Owner',
            self::Contact => 'Contact',
            self::Other => 'Other',
        };
    }
}
