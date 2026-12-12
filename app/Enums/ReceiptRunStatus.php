<?php

declare(strict_types=1);

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

enum ReceiptRunStatus: string implements HasColor, HasLabel
{
    case Queued = 'queued';
    case Running = 'running';
    case Finished = 'finished';
    case Failed = 'failed';

    public function getLabel(): string
    {
        return match ($this) {
            self::Queued => 'Waiting',
            self::Running => 'In progress',
            self::Finished => 'Finished',
            self::Failed => 'Stopped',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Queued => 'gray',
            self::Running => 'info',
            self::Finished => 'success',
            self::Failed => 'warning',
        };
    }

    /**
     * Whether the run still has work ahead of it.
     */
    public function isPending(): bool
    {
        return $this === self::Queued || $this === self::Running;
    }
}
