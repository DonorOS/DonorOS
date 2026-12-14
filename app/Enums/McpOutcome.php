<?php

declare(strict_types=1);

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/**
 * How an AI connection's request ended, as the audit log records it.
 */
enum McpOutcome: string implements HasColor, HasLabel
{
    /** It did what was asked. */
    case Succeeded = 'succeeded';

    /** A business rule or the arguments refused it. Nothing changed. */
    case Refused = 'refused';

    /** The connection may not use it: a scope, a role, or a switch said no. */
    case Denied = 'denied';

    /** Something went wrong in DonorOS. Nothing changed. */
    case Failed = 'failed';

    public function getLabel(): string
    {
        return match ($this) {
            self::Succeeded => 'Done',
            self::Refused => 'Refused',
            self::Denied => 'Not allowed',
            self::Failed => 'Failed',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Succeeded => 'success',
            self::Refused => 'warning',
            self::Denied => 'gray',
            self::Failed => 'danger',
        };
    }
}
