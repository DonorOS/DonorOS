<?php

declare(strict_types=1);

namespace App\Actions\Imports;

use App\Actions\Gifts\Data\DesignationData;
use App\Actions\Gifts\Data\GiftData;
use App\Actions\Gifts\Data\SoftCreditData;
use App\Actions\Gifts\RecordGiftAction;
use App\Actions\Gifts\ReverseGiftAction;
use App\Actions\Imports\Data\ImportRowOutcome;
use App\Enums\DuplicatePolicy;
use App\Enums\PaymentMethod;
use App\Enums\ReversalReason;
use App\Enums\SoftCreditType;
use App\Exceptions\InvariantViolationException;
use App\Models\Campaign;
use App\Models\Constituent;
use App\Models\Fund;
use App\Models\ImportRun;
use App\Models\ImportRunRow;
use App\Services\Imports\FundAndCampaignMatcher;
use App\Services\Imports\GiftRowInterpreter;
use App\Services\Imports\GiftRowParts;
use App\Services\Imports\ImportMatcher;
use App\Services\Money\MoneyService;
use App\Services\Organization\OrganizationSettingsService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Imports a gift from its row, or from the rows that share its ID, as a
 * posted gift through `RecordGiftAction`, so that every rule of the ledger
 * holds for it. A gift that was acknowledged before it came here says so,
 * and asks for no receipt.
 *
 * Rows that share a gift ID are one gift with a designation for each row.
 * The ledger is never edited, so the gift is recorded once, whole: what
 * comes back is what became of every one of its rows. A row with a
 * negative amount is a refund, recorded as a reversal of the gift it
 * names through `ReverseGiftAction`.
 */
final class ImportGiftRowAction
{
    public function __construct(
        private readonly GiftRowInterpreter $interpreter,
        private readonly ImportMatcher $matcher,
        private readonly FundAndCampaignMatcher $designations,
        private readonly KeepLegacyIdAction $legacyId,
        private readonly RecordGiftAction $record,
        private readonly ReverseGiftAction $reverse,
        private readonly MoneyService $money,
        private readonly OrganizationSettingsService $settings,
    ) {}

    /**
     * @param  Collection<int, ImportRunRow>|null  $parts  The rows that share the row's gift ID, the row among them, in order. Null when the row stands alone.
     *
     * @throws InvariantViolationException
     */
    public function handle(ImportRun $run, ImportRunRow $row, ?Collection $parts = null): ImportRowOutcome
    {
        return DB::transaction(function () use ($run, $row, $parts): ImportRowOutcome {
            $parts = array_values($parts?->all() ?? []);

            if ($this->interpreter->isRefund($row->parsed ?? [])) {
                return count($parts) < 2 ? $this->refund($run, $row) : ImportRowOutcome::failed('A refund needs an ID of its own. Nothing was recorded for the rows that share this one.');
            }

            return $this->gift($run, count($parts) < 2 ? [$row] : $parts);
        });
    }

    /**
     * @param  non-empty-list<ImportRunRow>  $parts
     */
    private function gift(ImportRun $run, array $parts): ImportRowOutcome
    {
        $values = $parts[0]->parsed ?? [];
        $source = $run->reference_source;
        $inMigration = $run->belongsToMigration();
        $refusal = $this->notWhole($parts);

        if ($refusal !== null) {
            return ImportRowOutcome::failed($refusal);
        }

        $donor = $this->matcher->donor($values, $source, byIdAlone: $inMigration);

        if (is_string($donor)) {
            // In a migration the donor passed the check as a row of the constituents, and that row was then refused.
            return ImportRowOutcome::failed($inMigration && is_string($values['constituent_legacy_id'] ?? null)
                ? "The donor, \"{$values['constituent_legacy_id']}\", was not imported, so this gift was not either."
                : $donor);
        }

        $amountCents = array_sum(array_map(fn (ImportRunRow $part): int => (int) ($part->parsed['amount_cents'] ?? 0), $parts));
        $match = $this->matcher->gift($donor, [...$values, 'amount_cents' => $amountCents], $source);

        if ($match !== null && ($run->duplicate_policy !== DuplicatePolicy::CreateNew || $match->isCertain)) {
            // The gift on file is now known by this ID as well, so the row is never taken for a new gift.
            $this->legacyId->handle($match->gift, $source, $values['legacy_gift_id']);

            return ImportRowOutcome::skipped("Already on file as gift {$match->gift->id}.", $donor, $match->gift);
        }

        $designations = $this->designationsOf($parts, $source);
        $softCredits = $this->softCreditsOf($parts, $source);

        if ($designations === null) {
            return ImportRowOutcome::failed($inMigration
                ? 'The fund or campaign this gift names was not imported, so this gift was not either.'
                : 'The fund or campaign this row names is no longer on file. Check the file again.');
        }

        if (is_string($softCredits)) {
            return ImportRowOutcome::failed($inMigration
                ? "The constituent this gift credits, \"{$softCredits}\", was not imported, so this gift was not either."
                : "No constituent has the legacy ID \"{$softCredits}\", whom this row gives a soft credit. Check the file again.");
        }

        $benefitCents = array_sum(array_map(fn (ImportRunRow $part): int => (int) ($part->parsed['fair_market_value_cents'] ?? 0), $parts));

        $gift = $this->record->handle(new GiftData(
            donor: $donor,
            giftDate: (string) $values['gift_date'],
            amountCents: $amountCents,
            paymentMethod: PaymentMethod::from((string) $values['payment_method']),
            designations: $designations,
            currency: $this->settings->currency(),
            fairMarketValueCents: $benefitCents,
            taxDeductibleCents: $this->deductibleCents($parts),
            checkNumber: $values['check_number'],
            assetDescription: $values['asset_description'],
            memo: $values['memo'],
            // A row that does not say leaves the donor's own preference to decide.
            isAnonymous: ($values['anonymous'] ?? false) === true ? true : null,
            softCredits: $softCredits,
            recordedBy: $run->createdBy,
            acknowledgedElsewhere: (bool) $values['acknowledged'],
        ));

        $this->legacyId->handle($gift, $source, $values['legacy_gift_id']);

        return ImportRowOutcome::created(
            count($parts) === 1
                ? "Recorded as gift {$gift->id} from {$donor->display_name}."
                : "Recorded as gift {$gift->id} from {$donor->display_name}: one gift, from the ".count($parts).' rows that share its ID.',
            $donor,
            $gift,
        );
    }

    /**
     * A refund, recorded against the gift it names for the amount and on
     * the date the row gives.
     */
    private function refund(ImportRun $run, ImportRunRow $row): ImportRowOutcome
    {
        $values = $row->parsed ?? [];
        $source = $run->reference_source;
        $refundOf = (string) $values['refund_of_legacy_gift_id'];
        $refunded = $this->matcher->refunded($refundOf, $source);
        $match = $this->matcher->refund($refunded, $values, $source);

        if ($match !== null && ($run->duplicate_policy !== DuplicatePolicy::CreateNew || $match->isCertain)) {
            $this->legacyId->handle($match->gift, $source, $values['legacy_gift_id']);

            return ImportRowOutcome::skipped("Already on file as gift {$match->gift->id}.", $match->gift->donor, $match->gift);
        }

        if ($refunded === null) {
            // The gift passed the check as an earlier row of the run, and that row was then refused.
            return ImportRowOutcome::failed("The gift this refunds, \"{$refundOf}\", was not imported, so this refund was not either.");
        }

        $reversal = $this->reverse->handle(
            $refunded,
            ReversalReason::Refund,
            amountCents: -(int) $values['amount_cents'],
            reversedOn: (string) $values['gift_date'],
            memo: $values['memo'],
            reversedBy: $run->createdBy,
        );

        $this->legacyId->handle($reversal, $source, $values['legacy_gift_id']);

        $amount = $this->money->format(-$reversal->amount_cents, $this->settings->currency());

        return ImportRowOutcome::created("Recorded as gift {$reversal->id}: a refund of {$amount} against gift {$refunded->id}.", $refunded->donor, $reversal);
    }

    /**
     * Why the rows cannot be recorded as one gift, if they cannot. The
     * check holds a gift back when one of its rows has a problem. This
     * asks again, of the rows as they stand now.
     *
     * @param  non-empty-list<ImportRunRow>  $parts
     */
    private function notWhole(array $parts): ?string
    {
        $head = $parts[0]->parsed ?? [];

        foreach ($parts as $part) {
            $values = $part->parsed ?? [];

            if (! $part->status->isImportable() || $this->interpreter->isRefund($values)) {
                return "Row {$part->row_number}, another part of this gift, was not imported, so this part was not either.";
            }

            // The donor the check found for each row, or, for a donor who was not on file then, the ID each row names.
            $agrees = $part->constituent_id === $parts[0]->constituent_id
                && ($part->constituent_id !== null || ($values['constituent_legacy_id'] ?? null) === ($head['constituent_legacy_id'] ?? null))
                && ($values['gift_date'] ?? null) === ($head['gift_date'] ?? null)
                && ($values['payment_method'] ?? null) === ($head['payment_method'] ?? null);

            if (! $agrees) {
                return "Row {$part->row_number} shares this gift's ID and does not agree with it on the donor, the date, or the payment method.";
            }
        }

        return count($parts) > GiftRowParts::MOST ? 'A gift can be split across at most '.GiftRowParts::MOST.' rows.' : null;
    }

    /**
     * A designation for each row, each found again now: a fund or campaign
     * named by legacy ID may have been imported since the check. Rows
     * that go to the same fund and campaign are one designation. Null when
     * a fund or campaign is not on file.
     *
     * @param  non-empty-list<ImportRunRow>  $parts
     * @return list<DesignationData>|null
     */
    private function designationsOf(array $parts, string $source): ?array
    {
        $lines = [];

        foreach ($parts as $part) {
            $values = $part->parsed ?? [];
            $fundLegacyId = $values['fund_legacy_id'] ?? null;
            $campaignLegacyId = $values['campaign_legacy_id'] ?? null;
            $campaignId = $values['campaign_id'] ?? null;

            $fund = is_string($fundLegacyId)
                ? $this->designations->fundByLegacyId($fundLegacyId, $source)
                : Fund::query()->whereKey($values['fund_id'] ?? null)->first();
            $campaign = match (true) {
                is_string($campaignLegacyId) => $this->designations->campaignByLegacyId($campaignLegacyId, $source),
                $campaignId !== null => Campaign::query()->whereKey($campaignId)->first(),
                default => null,
            };

            if ($fund === null || ($campaign === null && (is_string($campaignLegacyId) || $campaignId !== null))) {
                return null;
            }

            $key = "{$fund->id}:{$campaign?->id}";
            $lines[$key] ??= ['fund' => $fund, 'campaign' => $campaign, 'cents' => 0];
            $lines[$key]['cents'] += (int) $values['amount_cents'];
        }

        return array_map(
            // A gift of one designation gives it the whole amount, as a gift keyed by hand does.
            fn (array $line): DesignationData => new DesignationData($line['fund'], count($lines) === 1 ? null : $line['cents'], $line['campaign']),
            array_values($lines),
        );
    }

    /**
     * The soft credit each row gives, to the constituent found again by
     * legacy ID. What several rows give one constituent is one credit.
     * The legacy ID that names no one, when one does.
     *
     * @param  non-empty-list<ImportRunRow>  $parts
     * @return list<SoftCreditData>|string
     */
    private function softCreditsOf(array $parts, string $source): array|string
    {
        $credits = [];

        foreach ($parts as $part) {
            $values = $part->parsed ?? [];
            $legacyId = $values['soft_credit_legacy_id'] ?? null;

            if (! is_string($legacyId)) {
                continue;
            }

            $credited = $credits[$legacyId]['constituent'] ?? $this->matcher->constituentByLegacyId($legacyId, $source);

            if (! $credited instanceof Constituent) {
                return $legacyId;
            }

            $credits[$legacyId] ??= ['constituent' => $credited, 'type' => SoftCreditType::from((string) $values['soft_credit_type']), 'cents' => 0];
            $credits[$legacyId]['cents'] += (int) ($values['soft_credit_cents'] ?? $values['amount_cents']);
        }

        return array_map(
            fn (array $credit): SoftCreditData => new SoftCreditData($credit['constituent'], $credit['type'], $credit['cents']),
            array_values($credits),
        );
    }

    /**
     * The gift's tax-deductible amount: what its rows say, added up. A row
     * that does not say is deductible for its amount less the value of
     * its benefits. Null, for the ledger's own rule, when no row says.
     *
     * @param  non-empty-list<ImportRunRow>  $parts
     */
    private function deductibleCents(array $parts): ?int
    {
        $stated = array_filter($parts, fn (ImportRunRow $part): bool => ($part->parsed['tax_deductible_cents'] ?? null) !== null);

        if ($stated === []) {
            return null;
        }

        return array_sum(array_map(fn (ImportRunRow $part): int => (int) ($part->parsed['tax_deductible_cents']
            ?? ((int) ($part->parsed['amount_cents'] ?? 0) - (int) ($part->parsed['fair_market_value_cents'] ?? 0))), $parts));
    }
}
