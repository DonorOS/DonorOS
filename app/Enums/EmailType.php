<?php

declare(strict_types=1);

namespace App\Enums;

enum EmailType: string
{
    case Personal = 'personal';
    case Work = 'work';
    case Other = 'other';
}
