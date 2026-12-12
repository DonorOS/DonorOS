<?php

declare(strict_types=1);

namespace App\Enums;

enum DeliveryMethod: string
{
    case Email = 'email';
    case PdfPrint = 'pdf_print';
    case Letter = 'letter';
}
