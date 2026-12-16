<?php

declare(strict_types=1);

namespace App\Actions\Imports;

use App\Actions\Gifts\Data\DesignationData;
use App\Actions\Gifts\Data\GiftData;
use App\Actions\Gifts\RecordGiftAction;
use App\Actions\Imports\Data\ImportRowOutcome;
use App\Enums\DuplicatePolicy;
use App\Enums\PaymentMethod;
use App\Exceptions\InvariantViolationException;
use App\Models\Campaign;
use App\Models\Fund;
use App\Models\ImportRun;
use App\Models\ImportRunRow;
use App\Services\Imports\FundAndCampaignMatcher;
use App\Services\Imports\ImportMatcher;
use App\Services\Organization\OrganizationSettingsService;
use Illuminate\Support\Facades\DB;

/**
 * Imports one row of a gift file as a posted gift, through
 * `RecordGiftAction`, so that every rule of the ledger holds for it. A gift
 * that was acknowledged before it came here says so, and asks for no
 * receipt.
 */
final class ImportGiftRowAction
{
    public function __construct(
        private readonly ImportMatcher $matcher,
        private readonly FundAndCampaignMatcher $designations,
        private readonly KeepLegacyIdAction $legacyId,
        private readonly RecordGiftAction $record,
        private readonly OrganizationSettingsService $settings,
    ) {}

    /**
     * @throws InvariantViolationException
     */
    public function handle(ImportRun $run, ImportRunRow $row): ImportRowOutcome
    {
        return DB::transaction(function () use ($run, $row): ImportRowOutcome {
            $values = $row->parsed ?? [];
            $source = $run->reference_source;
            $inMigration = $run->belongsToMigration();
            $donor = $this->matcher->donor($values, $source, byIdAlone: $inMigration);

            if (is_string($donor)) {
                // In a migration the donor passed the check as a row of the constituents, and that row was then refused.
                return ImportRowOutcome::failed($inMigration && is_string($values['constituent_legacy_id'] ?? null)
                    ? "The donor, \"{$values['constituent_legacy_id']}\", was not imported, so this gift was not either."
                    : $donor);
            }

            $match = $this->matcher->gift($donor, $values, $source);

            if ($match !== null && ($run->duplicate_policy !== DuplicatePolicy::CreateNew || $match->isCertain)) {
                // The gift on file is now known by this ID as well, so the row is never taken for a new gift.
                $this->legacyId->handle($match->gift, $source, $values['legacy_gift_id']);

                return ImportRowOutcome::skipped("Already on file as gift {$match->gift->id}.", $donor, $match->gift);
            }

            $fundLegacyId = $values['fund_legacy_id'] ?? null;
            $campaignLegacyId = $values['campaign_legacy_id'] ?? null;
            $campaignId = $values['campaign_id'] ?? null;

            // Each is found again now: a fund or campaign named by legacy ID may have been imported since the check.
            $fund = is_string($fundLegacyId)
                ? $this->designations->fundByLegacyId($fundLegacyId, $source)
                : Fund::query()->whereKey($values['fund_id'] ?? null)->first();
            $campaign = match (true) {
                is_string($campaignLegacyId) => $this->designations->campaignByLegacyId($campaignLegacyId, $source),
                $campaignId !== null => Campaign::query()->whereKey($campaignId)->first(),
                default => null,
            };

            if ($fund === null || ($campaign === null && (is_string($campaignLegacyId) || $campaignId !== null))) {
                return ImportRowOutcome::failed($inMigration
                    ? 'The fund or campaign this gift names was not imported, so this gift was not either.'
                    : 'The fund or campaign this row names is no longer on file. Check the file again.');
            }

            $gift = $this->record->handle(new GiftData(
                donor: $donor,
                giftDate: (string) $values['gift_date'],
                amountCents: (int) $values['amount_cents'],
                paymentMethod: PaymentMethod::from((string) $values['payment_method']),
                designations: [new DesignationData($fund, campaign: $campaign)],
                currency: $this->settings->currency(),
                fairMarketValueCents: (int) $values['fair_market_value_cents'],
                taxDeductibleCents: $values['tax_deductible_cents'] === null ? null : (int) $values['tax_deductible_cents'],
                checkNumber: $values['check_number'],
                assetDescription: $values['asset_description'],
                memo: $values['memo'],
                recordedBy: $run->createdBy,
                acknowledgedElsewhere: (bool) $values['acknowledged'],
            ));

            $this->legacyId->handle($gift, $source, $values['legacy_gift_id']);

            return ImportRowOutcome::created("Recorded as gift {$gift->id} from {$donor->display_name}.", $donor, $gift);
        });
    }
}
