<?php

declare(strict_types=1);

namespace App\Services\Imports\Checks;

use App\Enums\ImportType;
use App\Models\ImportRun;
use App\Models\ImportRunRow;
use App\Services\Imports\Data\RowFinding;
use App\Services\Imports\FundAndCampaignMatcher;
use App\Services\Imports\GiftRowInterpreter;
use App\Services\Imports\ImportMatcher;
use App\Services\Imports\ImportRowKeys;
use App\Services\Imports\SiblingRowResolver;
use App\Services\Money\MoneyService;
use App\Services\Organization\OrganizationSettingsService;

/**
 * Checks one row of a gift import: whether it can be read, who gave it,
 * where it goes, and whether the gift is already on file.
 */
final class GiftRowCheck
{
    public function __construct(
        private readonly GiftRowInterpreter $interpreter,
        private readonly ImportMatcher $matcher,
        private readonly FundAndCampaignMatcher $designations,
        private readonly ImportRowKeys $rows,
        private readonly SiblingRowResolver $siblings,
        private readonly MoneyService $money,
        private readonly OrganizationSettingsService $settings,
    ) {}

    /**
     * @param  array<string, string>  $fields  The row's value for each matched field.
     */
    public function handle(ImportRun $run, ImportRunRow $row, array $fields): RowFinding
    {
        $parsed = $this->interpreter->interpret($fields, $run);
        $values = $parsed->values;

        if ($parsed->hasIssues()) {
            return RowFinding::issue(implode(' ', $parsed->issues), $values);
        }

        $source = $run->reference_source;

        if ($run->belongsToMigration() && ! is_string($values['legacy_gift_id'] ?? null)) {
            return RowFinding::issue('This gift has no ID from the system it comes from. Without one it could not be told from a copy of itself if the migration were run again.', $values);
        }

        $donor = $this->matcher->donor($values, $source, byIdAlone: $run->belongsToMigration());

        if (is_string($donor)) {
            // In a migration the donor may be a row of the constituents, checked and not yet imported.
            $waiting = $this->waiting($run, ImportType::Constituents, $values['constituent_legacy_id'] ?? null, 'donor');

            if ($waiting !== true) {
                return RowFinding::issue($waiting ?? $donor, $values);
            }

            $donor = null;
        }

        $missing = $this->missingDesignation($run, $values);

        if ($missing !== null) {
            return RowFinding::issue($missing, $values, $donor);
        }

        $keys = $this->keys($values);
        $earlierRow = $this->rows->earlierRow($run, $row->row_number, ...$keys);

        $this->rows->remember($run, $row->row_number, ...$keys);

        if ($earlierRow !== null) {
            return RowFinding::issue(
                "Gift ID \"{$values['legacy_gift_id']}\" is also on row {$earlierRow} of this file. Each gift needs an ID of its own.",
                $values,
                $donor,
            );
        }

        // A donor who is not on file yet has no gift on file.
        $match = $donor === null ? null : $this->matcher->gift($donor, $values, $source);

        if ($donor === null || $match === null) {
            return RowFinding::fresh($values, $donor);
        }

        if ($match->isCertain) {
            return RowFinding::onFile("Already on file as gift {$match->gift->id}, with the same legacy ID.", $values, $donor, $match->gift);
        }

        $amount = $this->money->format($match->gift->amount_cents, $this->settings->currency());
        $described = "gift {$match->gift->id}: {$amount} from {$donor->display_name} on {$match->gift->gift_date->format('n/j/Y')}";

        // A migration records every gift its source holds, and takes only a legacy ID as proof that one is on file.
        return $run->belongsToMigration()
            ? RowFinding::lookAlike("Looks like {$described}. Comes in as a gift of its own.", $values, $donor)
            : RowFinding::onFile("Already on file as {$described}.", $values, $donor, $match->gift);
    }

    /**
     * What makes a row the same as another row of its run.
     *
     * @param  array<string, mixed>  $values
     * @return list<string>
     */
    private function keys(array $values): array
    {
        return is_string($values['legacy_gift_id'] ?? null) ? ["gift:{$values['legacy_gift_id']}"] : [];
    }

    /**
     * The reason a fund or campaign the row names by legacy ID cannot be
     * found, if either cannot.
     *
     * @param  array<string, mixed>  $values
     */
    private function missingDesignation(ImportRun $run, array $values): ?string
    {
        $source = $run->reference_source;
        $fund = $values['fund_legacy_id'] ?? null;
        $campaign = $values['campaign_legacy_id'] ?? null;

        if (is_string($fund) && $this->designations->fundByLegacyId($fund, $source) === null) {
            $waiting = $this->waiting($run, ImportType::Funds, $fund, 'fund');

            if ($waiting !== true) {
                return $waiting ?? "No fund has the legacy ID \"{$fund}\". Import funds first, or correct the ID.";
            }
        }

        if (is_string($campaign) && $this->designations->campaignByLegacyId($campaign, $source) === null) {
            $waiting = $this->waiting($run, ImportType::Campaigns, $campaign, 'campaign');

            if ($waiting !== true) {
                return $waiting ?? "No campaign has the legacy ID \"{$campaign}\". Import campaigns first, or correct the ID.";
            }
        }

        return null;
    }

    /**
     * Whether a record the gift names, which is not on file, is waiting
     * among the rows of the same migration: true when its row passed the
     * check, and the reason when that row has a problem or no row holds
     * it. Null when the migration brings over no records of that kind, or
     * the run is in no migration.
     */
    private function waiting(ImportRun $run, ImportType $type, mixed $legacyId, string $as): true|string|null
    {
        if (! is_string($legacyId) || ! $this->siblings->brings($run, $type)) {
            return null;
        }

        $row = $this->siblings->find($run, $type, $legacyId);

        return match (true) {
            $row === null => "The {$as}, \"{$legacyId}\", is not among the {$type->noun(2)} of this migration, and is not on file.",
            $row->passed => true,
            default => "The {$as}, \"{$legacyId}\", is on row {$row->rowNumber} of the {$type->noun(2)}, and that row has a problem. This gift can be imported once that row is.",
        };
    }
}
