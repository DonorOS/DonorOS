<?php

declare(strict_types=1);

namespace App\Services\Imports\Checks;

use App\Models\ImportRun;
use App\Models\ImportRunRow;
use App\Services\Imports\Data\RowFinding;
use App\Services\Imports\FundAndCampaignMatcher;
use App\Services\Imports\FundRowInterpreter;

/**
 * Checks one row of a fund import: whether it can be read, and whether it
 * describes a fund on file or an earlier row.
 */
final class FundRowCheck
{
    public function __construct(
        private readonly FundRowInterpreter $interpreter,
        private readonly FundAndCampaignMatcher $matcher,
    ) {}

    /**
     * @param  array<string, string>  $fields  The row's value for each matched field.
     * @param  array<string, int>  $seen  The row each key was first seen on, added to as rows pass.
     */
    public function handle(ImportRun $run, ImportRunRow $row, array $fields, array &$seen): RowFinding
    {
        $parsed = $this->interpreter->interpret($fields);

        if ($parsed->hasIssues()) {
            return RowFinding::issue(implode(' ', $parsed->issues), $parsed->values);
        }

        $match = $this->matcher->fund($parsed->values, $run->reference_source);
        $earlierRow = null;

        foreach ($this->keys($parsed->values) as $key) {
            $earlierRow ??= $seen[$key] ?? null;
            $seen[$key] ??= $row->row_number;
        }

        return match (true) {
            $match !== null => RowFinding::onFile("Already on file as {$match->fund->name}, with the same {$match->by}.", $parsed->values, $match->fund),
            $earlierRow !== null => RowFinding::onFile("The same as row {$earlierRow} of this file.", $parsed->values),
            default => RowFinding::fresh($parsed->values),
        };
    }

    /**
     * What makes a row the same as another row of its run: no two funds
     * share a legacy ID, a code, or a name.
     *
     * @param  array<string, mixed>  $values
     * @return list<string>
     */
    public function keys(array $values): array
    {
        return array_values(array_filter([
            is_string($values['legacy_id'] ?? null) ? "id:{$values['legacy_id']}" : null,
            is_string($values['code'] ?? null) ? 'code:'.mb_strtolower($values['code']) : null,
            is_string($values['name'] ?? null) ? 'name:'.mb_strtolower($values['name']) : null,
        ]));
    }
}
