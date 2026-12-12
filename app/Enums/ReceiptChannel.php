<?php

declare(strict_types=1);

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * How a receipt can reach its recipient, given what is on file and what
 * they have consented to.
 */
enum ReceiptChannel: string implements HasLabel
{
    case Email = 'email';
    case Print = 'print';
    case MissingAddress = 'missing_address';
    case NotPermitted = 'not_permitted';

    public function getLabel(): string
    {
        return match ($this) {
            self::Email => 'Ready to email',
            self::Print => 'Needs printed mail',
            self::MissingAddress => 'Missing a mailing address',
            self::NotPermitted => 'No permitted way to send',
        };
    }

    /**
     * Whether a receipt can be sent this way at all.
     */
    public function canBeSent(): bool
    {
        return $this === self::Email || $this === self::Print;
    }

    public function deliveryMethod(): DeliveryMethod
    {
        return $this === self::Email ? DeliveryMethod::Email : DeliveryMethod::PdfPrint;
    }
}
