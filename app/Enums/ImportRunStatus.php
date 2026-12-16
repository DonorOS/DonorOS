<?php

declare(strict_types=1);

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/**
 * Where an import stands, from the upload, or the first page read from a
 * source, to the last row.
 */
enum ImportRunStatus: string implements HasColor, HasLabel
{
    case Staging = 'staging';
    case Mapping = 'mapping';
    case Checking = 'checking';
    case Ready = 'ready';
    case Importing = 'importing';
    case Finished = 'finished';
    case Failed = 'failed';
    case Canceled = 'canceled';

    public function getLabel(): string
    {
        return match ($this) {
            self::Staging => 'Reading',
            self::Mapping => 'Matching columns',
            self::Checking => 'Checking',
            self::Ready => 'Ready to import',
            self::Importing => 'Importing',
            self::Finished => 'Finished',
            self::Failed => 'Stopped',
            self::Canceled => 'Discarded',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Mapping, self::Ready => 'warning',
            self::Staging, self::Checking, self::Importing => 'info',
            self::Finished => 'success',
            self::Failed => 'danger',
            self::Canceled => 'gray',
        };
    }

    /**
     * Whether the queue is working on the run.
     */
    public function isWorking(): bool
    {
        return $this === self::Staging || $this === self::Checking || $this === self::Importing;
    }

    /**
     * Whether the run is waiting on a person.
     */
    public function isWaiting(): bool
    {
        return $this === self::Mapping || $this === self::Ready;
    }
}
