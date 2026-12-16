<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Models\Campaign;
use App\Models\Fund;
use App\Services\Imports\Data\CampaignMatch;
use App\Services\Imports\Data\FundMatch;
use Illuminate\Database\Eloquent\Builder;

/**
 * Finds the fund or the campaign on file that a row describes, or that a
 * gift row names by the identifier it had before.
 *
 * A legacy ID names one record and settles the question. Without one, a
 * fund is the same when its code or its name is, and so is a campaign,
 * except that campaigns may share a name: a name more than one of them has
 * is never taken for any of them.
 */
final class FundAndCampaignMatcher
{
    /**
     * @param  array<string, mixed>  $values  A fund row as `FundRowInterpreter` read it.
     * @param  string  $source  The name the run keeps identifiers under.
     */
    public function fund(array $values, string $source): ?FundMatch
    {
        $legacyId = $values['legacy_id'] ?? null;

        if (is_string($legacyId)) {
            $match = $this->fundByLegacyId($legacyId, $source);

            if ($match !== null) {
                return new FundMatch($match, 'legacy ID', isCertain: true);
            }
        }

        foreach (['code' => $values['code'] ?? null, 'name' => $values['name'] ?? null] as $column => $value) {
            $match = is_string($value) ? $this->inUseFirst(Fund::query(), $column, $value)->first() : null;

            if ($match !== null) {
                return new FundMatch($match, $column);
            }
        }

        return null;
    }

    /**
     * The campaign a row describes, or the reason no one campaign can be
     * chosen for it.
     *
     * @param  array<string, mixed>  $values  A campaign row as `CampaignRowInterpreter` read it.
     * @param  string  $source  The name the run keeps identifiers under.
     */
    public function campaign(array $values, string $source): CampaignMatch|string|null
    {
        $legacyId = $values['legacy_id'] ?? null;

        if (is_string($legacyId)) {
            $match = $this->campaignByLegacyId($legacyId, $source);

            if ($match !== null) {
                return new CampaignMatch($match, 'legacy ID', isCertain: true);
            }
        }

        $code = $values['code'] ?? null;
        $match = is_string($code) ? $this->inUseFirst(Campaign::query(), 'code', $code)->first() : null;

        if ($match !== null) {
            return new CampaignMatch($match, 'code');
        }

        $name = $values['name'] ?? null;

        if (! is_string($name)) {
            return null;
        }

        // A campaign that already goes by another ID from this source is a different campaign of the same name.
        $named = $this->campaignNamed($name, is_string($legacyId) ? $source : null);

        return $named instanceof Campaign ? new CampaignMatch($named, 'name') : $named;
    }

    public function fundByLegacyId(string $legacyId, string $source): ?Fund
    {
        return Fund::query()
            ->whereHas('externalReferences', fn (Builder $query) => $query->where('source', $source)->where('external_id', $legacyId))
            ->orderBy('id')
            ->first();
    }

    public function campaignByLegacyId(string $legacyId, string $source): ?Campaign
    {
        return Campaign::query()
            ->whereHas('externalReferences', fn (Builder $query) => $query->where('source', $source)->where('external_id', $legacyId))
            ->orderBy('id')
            ->first();
    }

    /**
     * The campaign a name or a code stands for: the one with that code, or
     * failing that the one with that name. A reason comes back when several
     * campaigns in use share the name.
     */
    public function campaignCalled(string $nameOrCode): Campaign|string|null
    {
        return $this->inUseFirst(Campaign::query(), 'code', $nameOrCode)->first() ?? $this->campaignNamed($nameOrCode);
    }

    /**
     * The one campaign of a name. Campaigns in use come before archived
     * ones, and a name that more than one of the first has is a reason and
     * not a choice.
     *
     * @param  string|null  $withoutIdFrom  Leave out campaigns that carry an identifier from this source.
     */
    private function campaignNamed(string $name, ?string $withoutIdFrom = null): Campaign|string|null
    {
        $named = $this->inUseFirst(Campaign::query(), 'name', $name)
            ->when($withoutIdFrom !== null, fn (Builder $query) => $query
                ->whereDoesntHave('externalReferences', fn (Builder $query) => $query->where('source', $withoutIdFrom)))
            ->limit(3)
            ->get();

        $first = $named->first();

        if ($first === null) {
            return null;
        }

        $alike = $named->filter(fn (Campaign $campaign): bool => $campaign->isArchived() === $first->isArchived());

        return $alike->count() === 1
            ? $first
            : "More than one campaign is named \"{$name}\". Use the campaign's code or its legacy ID to say which.";
    }

    /**
     * Records whose column holds a value, whatever its case, with those in
     * use before those that are archived.
     *
     * @template TModel of Fund|Campaign
     *
     * @param  Builder<TModel>  $query
     * @param  'code'|'name'  $column
     * @return Builder<TModel>
     */
    private function inUseFirst(Builder $query, string $column, string $value): Builder
    {
        $value = mb_strtolower(trim((string) preg_replace('/\s+/', ' ', $value)));

        return ($column === 'code' ? $query->whereRaw('lower(code) = ?', [$value]) : $query->whereRaw('lower(name) = ?', [$value]))
            ->orderByRaw('archived_at is not null')
            ->orderBy('id');
    }
}
