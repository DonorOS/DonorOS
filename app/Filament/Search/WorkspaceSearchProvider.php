<?php

declare(strict_types=1);

namespace App\Filament\Search;

use App\Enums\HouseholdRole;
use App\Enums\ProfileScope;
use App\Filament\Resources\Constituents\ConstituentResource;
use App\Models\Constituent;
use App\Models\Household;
use App\Services\Search\LiteralSearchService;
use Filament\GlobalSearch\GlobalSearchResult;
use Filament\GlobalSearch\GlobalSearchResults;
use Filament\GlobalSearch\Providers\DefaultGlobalSearchProvider;

/**
 * Global search over every resource, plus households.
 *
 * A household has no page of its own: a result opens the household view of
 * its primary member's profile. Households of one are left out, because the
 * person is already in the results.
 */
final class WorkspaceSearchProvider extends DefaultGlobalSearchProvider
{
    private const int HOUSEHOLD_LIMIT = 10;

    public function getResults(string $query): GlobalSearchResults
    {
        $results = parent::getResults($query) ?? GlobalSearchResults::make();

        if (! ConstituentResource::canAccess()) {
            return $results;
        }

        $households = app(LiteralSearchService::class)
            ->whereContains(Household::query(), 'name', $query)
            ->has('members', '>', 1)
            ->with(['members' => fn ($members) => $members->orderBy('id')])
            ->orderBy('name')
            ->limit(self::HOUSEHOLD_LIMIT)
            ->get()
            ->map(function (Household $household): GlobalSearchResult {
                $primary = $household->members->first(fn (Constituent $member): bool => $member->household_role === HouseholdRole::Primary)
                    ?? $household->members->firstOrFail();

                return new GlobalSearchResult(
                    title: $household->name,
                    url: ConstituentResource::getUrl('view', ['record' => $primary, 'scope' => ProfileScope::Household->value]),
                    details: ['Members' => $household->members->pluck('display_name')->join(', ')],
                );
            });

        if ($households->isNotEmpty()) {
            $results->category('Households', $households);
        }

        return $results;
    }
}
