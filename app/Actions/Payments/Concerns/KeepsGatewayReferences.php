<?php

declare(strict_types=1);

namespace App\Actions\Payments\Concerns;

use App\Models\ExternalReference;
use Illuminate\Database\Eloquent\Model;

/**
 * Keeps a gateway's identifiers for a record, so that a later event about
 * the same payment or customer finds it.
 */
trait KeepsGatewayReferences
{
    /**
     * @param  list<string>  $identifiers
     */
    private function keepReferences(string $provider, Model $record, array $identifiers): void
    {
        foreach ($identifiers as $identifier) {
            ExternalReference::query()->firstOrCreate(
                ['source' => $provider, 'referenceable_type' => $record->getMorphClass(), 'external_id' => $identifier],
                ['referenceable_id' => $record->getKey()],
            );
        }
    }

    /**
     * The key of the record a gateway identifier was kept for.
     *
     * @param  list<string>  $identifiers
     */
    private function referencedKey(string $provider, Model $kind, array $identifiers): ?int
    {
        $key = ExternalReference::query()
            ->where('source', $provider)
            ->where('referenceable_type', $kind->getMorphClass())
            ->whereIn('external_id', $identifiers)
            ->orderBy('id')
            ->value('referenceable_id');

        return $key === null ? null : (int) $key;
    }
}
