<?php

declare(strict_types=1);

namespace App\Services\Imports\Checks;

use App\Enums\ImportRowStatus;
use App\Enums\ImportType;
use App\Models\Constituent;
use App\Models\ImportRun;
use App\Models\ImportRunRow;
use App\Services\Imports\Data\RowFinding;
use App\Services\Imports\FundAndCampaignMatcher;
use App\Services\Imports\GiftRowInterpreter;
use App\Services\Imports\GiftRowParts;
use App\Services\Imports\ImportMatcher;
use App\Services\Imports\SiblingRowResolver;
use App\Services\Money\MoneyService;
use App\Services\Organization\OrganizationSettingsService;
use Illuminate\Database\Eloquent\Collection;

/**
 * Checks one row of a gift import: whether it can be read, who gave it,
 * where it goes, and whether the gift is already on file.
 *
 * Rows that share a gift ID are the parts of one gift, each a designation
 * of it. A later part is checked against the parts before it, and the
 * gift is then looked for on file by the total of its parts so far. A
 * problem with one part holds every part back. A row with a negative
 * amount is a refund of a gift that is on file or on an earlier row.
 */
final class GiftRowCheck
{
    /**
     * How a row is told that it waits for another row of its gift.
     */
    private const string HELD_BACK = 'The parts of a gift are imported together, so this one is held back.';

    public function __construct(
        private readonly GiftRowInterpreter $interpreter,
        private readonly ImportMatcher $matcher,
        private readonly FundAndCampaignMatcher $designations,
        private readonly GiftRowParts $parts,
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
        $legacyId = $values['legacy_gift_id'] ?? null;
        $isRefund = $this->interpreter->isRefund($values);
        $donor = null;

        $problem = match (true) {
            $parsed->hasIssues() => implode(' ', $parsed->issues),
            $run->belongsToMigration() && ! is_string($legacyId) => 'This '.($isRefund ? 'refund' : 'gift').' has no ID from the system it comes from. Without one it could not be told from a copy of itself if the migration were run again.',
            $isRefund => null,
            default => $this->problem($run, $values, $donor),
        };

        $earlier = is_string($legacyId) ? $this->parts->before($run, $row->row_number, $legacyId) : null;

        if ($earlier !== null && $earlier->isNotEmpty()) {
            return $this->laterPart($run, $row, $values, $donor, $problem, $earlier);
        }

        return match (true) {
            $problem !== null => RowFinding::issue($problem, $values, $donor),
            $isRefund => $this->refund($run, $row, $values),
            default => $this->standing($run, $row, $values, $donor, (int) $values['amount_cents']),
        };
    }

    /**
     * A row that could not be read at all, which may still say which gift
     * it is part of. That gift is held back with it.
     *
     * @param  array<string, string>  $fields
     */
    public function unreadable(ImportRun $run, ImportRunRow $row, array $fields, string $problem): RowFinding
    {
        $legacyId = ($fields['legacy_gift_id'] ?? '') === '' ? null : $fields['legacy_gift_id'];

        if ($legacyId !== null) {
            $this->holdBack($run, $row, $legacyId);
        }

        return RowFinding::unread($problem, $legacyId);
    }

    /**
     * A row whose gift ID an earlier row has: the next part of that gift.
     *
     * @param  array<string, mixed>  $values
     * @param  Collection<int, ImportRunRow>  $earlier
     */
    private function laterPart(ImportRun $run, ImportRunRow $row, array $values, ?Constituent $donor, ?string $problem, Collection $earlier): RowFinding
    {
        $legacyId = (string) $values['legacy_gift_id'];
        $first = $earlier->first();
        $held = $earlier->filter(fn (ImportRunRow $part): bool => ! $part->status->isImportable());

        if ($first === null || $held->isNotEmpty()) {
            // The row that has the problem, and not one that only waits for it.
            $cause = $held->first(fn (ImportRunRow $part): bool => ! str_ends_with((string) $part->message, self::HELD_BACK)) ?? $held->first();

            return RowFinding::issue($problem ?? $this->heldBackBy($cause ?? $row), $values, $donor);
        }

        $problem ??= $this->disagreement($values, $donor, $first, $earlier->count());

        if ($problem !== null) {
            $this->holdBack($run, $row, $legacyId);

            return RowFinding::issue($problem, $values, $donor);
        }

        // The gift on file, if there is one, is the gift of every part. It is looked for by what the parts come to.
        $totalCents = (int) $values['amount_cents'] + (int) $earlier->sum(fn (ImportRunRow $part): int => (int) ($part->parsed['amount_cents'] ?? 0));
        $finding = $this->standing($run, $row, $values, $donor, $totalCents);
        $isLookAlike = $finding->status === ImportRowStatus::New && $finding->message !== null;

        $this->parts->mark($run, $row->row_number, $legacyId, [
            'status' => $finding->status,
            'message' => $isLookAlike ? null : $finding->message,
            'gift_id' => $finding->giftId,
        ]);

        if (! $isLookAlike) {
            return $finding;
        }

        // One note for the gift, with its first row, so that a gift is counted once among those that look like one on file.
        $this->parts->note($first, (string) $finding->message);

        return RowFinding::fresh($values, $donor);
    }

    /**
     * Why a row cannot be a part of the gift its ID names, if it cannot.
     *
     * @param  array<string, mixed>  $values
     */
    private function disagreement(array $values, ?Constituent $donor, ImportRunRow $first, int $partsBefore): ?string
    {
        $legacyId = (string) $values['legacy_gift_id'];
        $head = $first->parsed ?? [];
        $also = "Gift ID \"{$legacyId}\" is also on row {$first->row_number}";

        if ($this->interpreter->isRefund($values) || $this->interpreter->isRefund($head)) {
            return "{$also}. A refund needs an ID of its own, apart from the gift's and from any other refund's.";
        }

        if ($partsBefore >= GiftRowParts::MOST) {
            return 'A gift can be split across at most '.GiftRowParts::MOST.' rows.';
        }

        $different = match (true) {
            $donor?->id !== $first->constituent_id => 'donor',
            // Neither row's donor is on file yet: in a migration each is a row of the constituents, named by ID.
            $donor === null && ($values['constituent_legacy_id'] ?? null) !== ($head['constituent_legacy_id'] ?? null) => 'donor',
            ($values['gift_date'] ?? null) !== ($head['gift_date'] ?? null) => 'gift date',
            ($values['payment_method'] ?? null) !== ($head['payment_method'] ?? null) => 'payment method',
            default => null,
        };

        return $different === null
            ? null
            : "{$also}, with a different {$different}. Rows that share a gift ID are the parts of one gift, and agree on its donor, date, and payment method.";
    }

    /**
     * Hold back the rows before a row that share its gift ID: the row has
     * a problem, and the parts of a gift are imported together.
     */
    private function holdBack(ImportRun $run, ImportRunRow $row, string $legacyId): void
    {
        $this->parts->mark($run, $row->row_number, $legacyId, [
            'status' => ImportRowStatus::Issue,
            'message' => $this->heldBackBy($row),
            'gift_id' => null,
        ]);
    }

    private function heldBackBy(ImportRunRow $row): string
    {
        return "Row {$row->row_number}, another part of this gift, has a problem. ".self::HELD_BACK;
    }

    /**
     * What keeps a gift row out of the import, if anything does: its
     * donor, its fund or campaign, or the constituent it credits cannot be
     * found. The donor is given back when one is on file.
     *
     * @param  array<string, mixed>  $values
     */
    private function problem(ImportRun $run, array $values, ?Constituent &$donor): ?string
    {
        $found = $this->matcher->donor($values, $run->reference_source, byIdAlone: $run->belongsToMigration());

        if (is_string($found)) {
            // In a migration the donor may be a row of the constituents, checked and not yet imported.
            $waiting = $this->siblings->waiting($run, ImportType::Constituents, $values['constituent_legacy_id'] ?? null, 'donor', 'gift');

            if ($waiting !== true) {
                return $waiting ?? $found;
            }
        } else {
            $donor = $found;
        }

        return $this->missingDesignation($run, $values) ?? $this->softCreditProblem($run, $values, $donor);
    }

    /**
     * Whether the gift is new or on file, by its legacy ID or, failing
     * that, by its donor, its date, and its amount. A gift on file is the
     * gift of one ID: the matcher is told the row, and leaves out a gift
     * an earlier row with another ID is taken for, as the import will.
     *
     * @param  array<string, mixed>  $values
     * @param  int  $amountCents  The row's amount, or the total of the gift's parts so far.
     */
    private function standing(ImportRun $run, ImportRunRow $row, array $values, ?Constituent $donor, int $amountCents): RowFinding
    {
        // A donor who is not on file yet has no gift on file.
        $match = $donor === null ? null : $this->matcher->gift($donor, [...$values, 'amount_cents' => $amountCents], $run->reference_source, $row);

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
     * A refund: of a gift on file, or of one on an earlier row of the run.
     *
     * @param  array<string, mixed>  $values
     */
    private function refund(ImportRun $run, ImportRunRow $row, array $values): RowFinding
    {
        $source = $run->reference_source;
        $refundOf = (string) $values['refund_of_legacy_gift_id'];
        $refunded = $this->matcher->refunded($refundOf, $source);
        $match = $this->matcher->refund($refunded, $values, $source, $row);

        if ($match !== null && $match->isCertain) {
            return RowFinding::onFile("Already on file as gift {$match->gift->id}, with the same legacy ID.", $values, $match->gift->donor, $match->gift);
        }

        if ($refunded === null) {
            $waiting = $this->refundedRow($run, $row, $refundOf);

            return $waiting === null ? RowFinding::fresh($values) : RowFinding::issue($waiting, $values);
        }

        if ($match === null) {
            return RowFinding::fresh($values, $refunded->donor);
        }

        $amount = $this->money->format(-$match->gift->amount_cents, $this->settings->currency());
        $described = "{$amount} against gift {$refunded->id} on {$match->gift->gift_date->format('n/j/Y')}";

        return $run->belongsToMigration()
            ? RowFinding::lookAlike("Looks like the refund already on file: {$described}. Comes in as a refund of its own.", $values, $refunded->donor)
            : RowFinding::onFile("Already on file as a refund: {$described}.", $values, $refunded->donor, $match->gift);
    }

    /**
     * The reason a refund cannot wait for the gift it names, which is not
     * on file: no earlier row of the run is that gift, or the row that is
     * has a problem.
     */
    private function refundedRow(ImportRun $run, ImportRunRow $row, string $refundOf): ?string
    {
        $rows = $this->parts->before($run, $row->row_number, $refundOf);
        $refund = $rows->first(fn (ImportRunRow $part): bool => $this->interpreter->isRefund($part->parsed ?? []));
        $held = $rows->first(fn (ImportRunRow $part): bool => ! $part->status->isImportable());

        return match (true) {
            $rows->isEmpty() => "No gift has the legacy ID \"{$refundOf}\". A refund comes after the gift it refunds: on a later row of the same file, or once that gift is on file.",
            $refund !== null => "\"{$refundOf}\" is the refund on row {$refund->row_number}, and not a gift. A refund names the gift it refunds.",
            $held !== null => "The gift this refunds, \"{$refundOf}\", is on row {$held->row_number}, and that row has a problem. This refund can be imported once that gift is.",
            default => null,
        };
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
            $waiting = $this->siblings->waiting($run, ImportType::Funds, $fund, 'fund', 'gift');

            if ($waiting !== true) {
                return $waiting ?? "No fund has the legacy ID \"{$fund}\". Import funds first, or correct the ID.";
            }
        }

        if (is_string($campaign) && $this->designations->campaignByLegacyId($campaign, $source) === null) {
            $waiting = $this->siblings->waiting($run, ImportType::Campaigns, $campaign, 'campaign', 'gift');

            if ($waiting !== true) {
                return $waiting ?? "No campaign has the legacy ID \"{$campaign}\". Import campaigns first, or correct the ID.";
            }
        }

        return null;
    }

    /**
     * The reason the constituent a row gives a soft credit cannot take it,
     * if they cannot: no such constituent is on file or on its way, or
     * they are the donor.
     *
     * @param  array<string, mixed>  $values
     */
    private function softCreditProblem(ImportRun $run, array $values, ?Constituent $donor): ?string
    {
        $legacyId = $values['soft_credit_legacy_id'] ?? null;

        if (! is_string($legacyId)) {
            return null;
        }

        $credited = $this->matcher->constituentByLegacyId($legacyId, $run->reference_source);

        if ($legacyId === ($values['constituent_legacy_id'] ?? null) || ($credited !== null && $donor !== null && $credited->is($donor))) {
            return 'A donor cannot be soft-credited on their own gift.';
        }

        if ($credited !== null) {
            return null;
        }

        $waiting = $this->siblings->waiting($run, ImportType::Constituents, $legacyId, 'constituent this gift credits', 'gift');

        return $waiting === true
            ? null
            : ($waiting ?? "No constituent has the legacy ID \"{$legacyId}\", whom this row gives a soft credit. Import constituents first, or correct the ID.");
    }
}
