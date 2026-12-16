<?php

declare(strict_types=1);

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/**
 * Where a migration from another system stands. Its runs are read and
 * checked one after another, a person sees what they would do, and only
 * then are they imported, in order.
 */
enum ImportMigrationStatus: string implements HasColor, HasLabel
{
    case Checking = 'checking';
    case Ready = 'ready';
    case Importing = 'importing';
    case Finished = 'finished';
    case Failed = 'failed';
    case Canceled = 'canceled';

    public function getLabel(): string
    {
        return match ($this) {
            self::Checking => 'Reading and checking',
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
            self::Ready => 'warning',
            self::Checking, self::Importing => 'info',
            self::Finished => 'success',
            self::Failed => 'danger',
            self::Canceled => 'gray',
        };
    }

    /**
     * Whether the queue is working on the migration.
     */
    public function isWorking(): bool
    {
        return $this === self::Checking || $this === self::Importing;
    }

    /**
     * Whether a migration in this state still has work ahead of it, so
     * that another from the same source would get in its way.
     */
    public function isOpen(): bool
    {
        return ! in_array($this, [self::Finished, self::Canceled], true);
    }
}
