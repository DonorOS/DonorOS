<?php

declare(strict_types=1);

namespace App\Actions\Imports;

use App\Models\Campaign;
use App\Models\Constituent;
use App\Models\ExternalReference;
use App\Models\Fund;
use App\Models\Gift;
use App\Models\Household;
use App\Models\Interaction;

/**
 * Keeps the identifier a record had in the system it came from, as an
 * external reference under the name of the import's source. A row that
 * names the identifier later, in this import or another, finds the record
 * by it.
 */
final class KeepLegacyIdAction
{
    /**
     * @param  string  $source  The name the run keeps identifiers under.
     * @param  mixed  $legacyId  Kept when it is text. An identifier already on file for a record of this kind is left where it is.
     * @return bool Whether the identifier was added.
     */
    public function handle(Campaign|Constituent|Fund|Gift|Household|Interaction $record, string $source, mixed $legacyId): bool
    {
        if (! is_string($legacyId) || $legacyId === '') {
            return false;
        }

        $isOnFile = ExternalReference::query()
            ->where('source', $source)
            ->where('referenceable_type', $record->getMorphClass())
            ->where('external_id', $legacyId)
            ->exists();

        if ($isOnFile) {
            return false;
        }

        $record->externalReferences()->create(['source' => $source, 'external_id' => $legacyId]);

        return true;
    }
}
