<?php

declare(strict_types=1);

namespace App\Filament\Resources\Constituents\Schemas;

use App\Actions\Affiliations\Data\AffiliationData;
use App\Enums\AffiliationRole;
use App\Models\Affiliation;
use Carbon\CarbonImmutable;

/**
 * Translates between `AffiliationForm` and `ManageAffiliationsAction`.
 */
final class AffiliationFormState
{
    /**
     * @param  array<string, mixed>  $state
     */
    public static function toData(array $state): AffiliationData
    {
        $date = fn (string $key): ?CarbonImmutable => filled($state[$key] ?? null) ? CarbonImmutable::parse((string) $state[$key])->startOfDay() : null;
        $role = $state['role'] ?? null;

        return new AffiliationData(
            role: $role instanceof AffiliationRole ? $role : AffiliationRole::from((string) $role),
            title: filled($state['title'] ?? null) ? trim((string) $state['title']) : null,
            startedOn: $date('started_on'),
            endedOn: $date('ended_on'),
            isPrimaryContact: (bool) ($state['is_primary_contact'] ?? false),
        );
    }

    /**
     * The values that fill the form for an existing affiliation.
     *
     * @return array<string, mixed>
     */
    public static function fromAffiliation(Affiliation $affiliation): array
    {
        return [
            ...$affiliation->only(['role', 'title', 'is_primary_contact']),
            'started_on' => $affiliation->started_on?->toDateString(),
            'ended_on' => $affiliation->ended_on?->toDateString(),
        ];
    }
}
