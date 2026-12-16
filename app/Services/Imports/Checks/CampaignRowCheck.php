<?php

declare(strict_types=1);

namespace App\Services\Imports\Checks;

use App\Enums\ImportRowStatus;
use App\Models\Campaign;
use App\Models\ImportRun;
use App\Models\ImportRunRow;
use App\Services\Imports\CampaignRowInterpreter;
use App\Services\Imports\Data\CampaignMatch;
use App\Services\Imports\Data\RowFinding;
use App\Services\Imports\FundAndCampaignMatcher;

/**
 * Checks one row of a campaign import: whether it can be read, whether the
 * campaign it is part of can be found, and whether it describes a campaign
 * on file or an earlier row.
 */
final class CampaignRowCheck
{
    public function __construct(
        private readonly CampaignRowInterpreter $interpreter,
        private readonly FundAndCampaignMatcher $matcher,
    ) {}

    /**
     * @param  array<string, string>  $fields  The row's value for each matched field.
     * @param  array<string, int>  $seen  The row each key was first seen on, added to as rows pass.
     */
    public function handle(ImportRun $run, ImportRunRow $row, array $fields, array &$seen): RowFinding
    {
        $parsed = $this->interpreter->interpret($fields, $run);
        $values = $parsed->values;

        if ($parsed->hasIssues()) {
            return RowFinding::issue(implode(' ', $parsed->issues), $values);
        }

        $match = $this->matcher->campaign($values, $run->reference_source);

        if (is_string($match)) {
            return RowFinding::issue($match, $values);
        }

        $missingParent = $this->missingParent($values, $run->reference_source, $seen);

        // The campaign it is part of is looked for before this row is remembered, so that none is found to be part of itself.
        $earlierRow = null;

        foreach ($this->identity($values) as $key) {
            $earlierRow ??= $seen[$key] ?? null;
        }

        $finding = match (true) {
            $match instanceof CampaignMatch => RowFinding::onFile("Already on file as {$match->campaign->name}, with the same {$match->by}.", $values, $match->campaign),
            $earlierRow !== null => RowFinding::onFile("The same as row {$earlierRow} of this file.", $values),
            $missingParent !== null => RowFinding::issue($missingParent, $values),
            default => RowFinding::fresh($values),
        };

        // A row that is left out is no campaign for a later row to be part of.
        if ($finding->status !== ImportRowStatus::Issue) {
            foreach ($this->keys($values) as $key) {
                $seen[$key] ??= $row->row_number;
            }
        }

        return $finding;
    }

    /**
     * What is remembered of a row for the rows after it: what makes it the
     * same as another, and the name a row that is part of it may call it by.
     *
     * @param  array<string, mixed>  $values
     * @return list<string>
     */
    public function keys(array $values): array
    {
        return [
            ...$this->identity($values),
            ...(is_string($values['name'] ?? null) ? ['named:'.mb_strtolower($values['name'])] : []),
        ];
    }

    /**
     * What makes a row the same as another row of its run. A campaign with
     * a legacy ID is the campaign of that ID, and of its code. One without
     * is the campaign of its code or its name. Two campaigns that their
     * source numbers apart may share a name.
     *
     * @param  array<string, mixed>  $values
     * @return list<string>
     */
    private function identity(array $values): array
    {
        $hasId = is_string($values['legacy_id'] ?? null);

        return array_values(array_filter([
            $hasId ? "id:{$values['legacy_id']}" : null,
            is_string($values['code'] ?? null) ? 'code:'.mb_strtolower($values['code']) : null,
            ! $hasId && is_string($values['name'] ?? null) ? 'name:'.mb_strtolower($values['name']) : null,
        ]));
    }

    /**
     * The reason the campaign this one is part of cannot be found, if it
     * names one and it cannot: it is neither on file nor on an earlier row.
     *
     * @param  array<string, mixed>  $values
     * @param  array<string, int>  $seen
     */
    private function missingParent(array $values, string $source, array $seen): ?string
    {
        $legacyId = $values['parent_legacy_id'] ?? null;
        $name = $values['parent'] ?? null;

        if (is_string($legacyId)) {
            return $this->matcher->campaignByLegacyId($legacyId, $source) !== null || isset($seen["id:{$legacyId}"])
                ? null
                : "No campaign has the legacy ID \"{$legacyId}\". Put the campaign this one is part of on an earlier row, or correct the ID.";
        }

        if (! is_string($name)) {
            return null;
        }

        $parent = $this->matcher->campaignCalled($name);
        $key = mb_strtolower(trim((string) preg_replace('/\s+/', ' ', $name)));

        return match (true) {
            $parent instanceof Campaign, isset($seen["code:{$key}"]), isset($seen["named:{$key}"]) => null,
            is_string($parent) => $parent,
            default => "No campaign is named \"{$name}\". Put the campaign this one is part of on an earlier row, or correct the name.",
        };
    }
}
