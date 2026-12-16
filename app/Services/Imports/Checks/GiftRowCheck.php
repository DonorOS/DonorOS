<?php

declare(strict_types=1);

namespace App\Services\Imports\Checks;

use App\Models\ImportRun;
use App\Models\ImportRunRow;
use App\Services\Imports\Data\RowFinding;
use App\Services\Imports\FundAndCampaignMatcher;
use App\Services\Imports\GiftRowInterpreter;
use App\Services\Imports\ImportMatcher;
use App\Services\Imports\ImportRowKeys;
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
        $donor = $this->matcher->donor($values, $source);

        if (is_string($donor)) {
            return RowFinding::issue($donor, $values);
        }

        $missing = $this->missingDesignation($values, $source);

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

        $match = $this->matcher->gift($donor, $values, $source);

        if ($match === null) {
            return RowFinding::fresh($values, $donor);
        }

        $amount = $this->money->format($match->gift->amount_cents, $this->settings->currency());

        return RowFinding::onFile(
            $match->isCertain
                ? "Already on file as gift {$match->gift->id}, with the same legacy ID."
                : "Already on file as gift {$match->gift->id}: {$amount} from {$donor->display_name} on {$match->gift->gift_date->format('n/j/Y')}.",
            $values,
            $donor,
            $match->gift,
        );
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
    private function missingDesignation(array $values, string $source): ?string
    {
        $fund = $values['fund_legacy_id'] ?? null;
        $campaign = $values['campaign_legacy_id'] ?? null;

        return match (true) {
            is_string($fund) && $this->designations->fundByLegacyId($fund, $source) === null => "No fund has the legacy ID \"{$fund}\". Import funds first, or correct the ID.",
            is_string($campaign) && $this->designations->campaignByLegacyId($campaign, $source) === null => "No campaign has the legacy ID \"{$campaign}\". Import campaigns first, or correct the ID.",
            default => null,
        };
    }
}
