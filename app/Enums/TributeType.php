<?php

declare(strict_types=1);

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

enum TributeType: string implements HasLabel
{
    case InHonorOf = 'in_honor_of';
    case InMemoryOf = 'in_memory_of';

    public function getLabel(): string
    {
        return match ($this) {
            self::InHonorOf => 'In honor of',
            self::InMemoryOf => 'In memory of',
        };
    }
}
