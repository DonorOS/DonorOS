<?php

declare(strict_types=1);

namespace App\Actions\Archiving;

use App\Models\Campaign;
use App\Models\Constituent;
use App\Models\CustomFieldDefinition;
use App\Models\Fund;
use App\Models\GivingPage;

/**
 * Takes a record out of use, or puts it back.
 *
 * An archived record stays in every report and total. It is no longer
 * offered for new work.
 */
final class ArchiveRecordAction
{
    public function archive(Campaign|Constituent|CustomFieldDefinition|Fund|GivingPage $record): void
    {
        if (! $record->isArchived()) {
            $record->forceFill([
                'archived_at' => now(),
                // An archived giving page no longer answers at /give.
                ...($record instanceof GivingPage ? ['is_default' => false] : []),
            ])->save();
        }
    }

    public function restore(Campaign|Constituent|CustomFieldDefinition|Fund|GivingPage $record): void
    {
        if ($record->isArchived()) {
            $record->forceFill(['archived_at' => null])->save();
        }
    }
}
