<?php

declare(strict_types=1);

namespace App\Enums;

enum PhoneType: string
{
    case Mobile = 'mobile';
    case Home = 'home';
    case Work = 'work';
    case Other = 'other';
}
