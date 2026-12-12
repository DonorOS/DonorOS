<?php

declare(strict_types=1);

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

enum DeliveryMethod: string implements HasLabel
{
    case Email = 'email';
    case PdfPrint = 'pdf_print';
    case Letter = 'letter';

    public function getLabel(): string
    {
        return match ($this) {
            self::Email => 'Email',
            self::PdfPrint => 'Printed PDF',
            self::Letter => 'Letter',
        };
    }
}
