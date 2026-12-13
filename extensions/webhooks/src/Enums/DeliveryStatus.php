<?php

declare(strict_types=1);

namespace DonorOS\Webhooks\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/**
 * What has become of a delivery.
 */
enum DeliveryStatus: string implements HasColor, HasLabel
{
    /** Waiting for its first attempt, or for the next one. */
    case Pending = 'pending';

    /** The receiver answered with a status from 200 to 299. */
    case Delivered = 'delivered';

    /** Every attempt failed, or the address was refused. */
    case Failed = 'failed';

    public function getLabel(): string
    {
        return match ($this) {
            self::Pending => 'Pending',
            self::Delivered => 'Delivered',
            self::Failed => 'Failed',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Pending => 'gray',
            self::Delivered => 'success',
            self::Failed => 'warning',
        };
    }
}
