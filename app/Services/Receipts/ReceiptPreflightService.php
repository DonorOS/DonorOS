<?php

declare(strict_types=1);

namespace App\Services\Receipts;

use App\Enums\ReceiptRunType;
use App\Enums\ReceiptType;
use App\Models\Constituent;
use App\Models\Gift;
use App\Models\GiftBatch;
use App\Models\Household;
use App\Models\Receipt;
use App\Models\ReceiptRun;
use App\Services\Giving\Data\Period;
use App\Services\Organization\OrganizationSettingsService;
use App\Services\Receipts\Data\ReceiptPreflight;
use App\Services\Receipts\Data\ReceiptRecipient;
use Illuminate\Database\Eloquent\Builder;

/**
 * Works out what a bulk run of receipts would issue and how each one can be
 * sent, before anything is issued.
 *
 * A run of receipts covers standing gifts that no receipt in force
 * acknowledges, one receipt to a gift. A run of year-end statements covers
 * everyone with a standing gift in the calendar year: a household of two or
 * more gets one joint statement, and anyone else gets their own. A recipient
 * who already has a statement in force for the year is left out.
 */
final class ReceiptPreflightService
{
    public function __construct(
        private readonly ReceiptDeliveryService $delivery,
        private readonly OrganizationSettingsService $settings,
    ) {}

    public function forRun(ReceiptRun $run): ReceiptPreflight
    {
        return match ($run->type) {
            ReceiptRunType::Batch => $run->batch === null ? new ReceiptPreflight([]) : $this->forBatch($run->batch),
            ReceiptRunType::Unacknowledged => $this->forUnacknowledged(),
            ReceiptRunType::AnnualStatements => $this->forYear((int) $run->tax_year),
        };
    }

    /**
     * The gifts of a posted batch that have no receipt yet.
     */
    public function forBatch(GiftBatch $batch): ReceiptPreflight
    {
        return $this->forGifts(Gift::query()->unacknowledged()->where('gifts.batch_id', $batch->id));
    }

    /**
     * Every standing gift that has no receipt yet.
     */
    public function forUnacknowledged(): ReceiptPreflight
    {
        return $this->forGifts(Gift::query()->unacknowledged());
    }

    /**
     * The statements for a calendar year that have not been issued.
     */
    public function forYear(int $year): ReceiptPreflight
    {
        $period = Period::year($year);

        $donorIds = $period->constrain(
            Gift::query()->standing()->where('gifts.currency', $this->settings->currency()),
            'gifts.gift_date',
        )->select('gifts.donor_id');

        $donors = Constituent::query()
            ->whereIn('id', $donorIds)
            ->with(['primaryEmail', 'addresses', 'household.addresses', 'household.members.primaryEmail'])
            ->orderBy('sort_name')
            ->orderBy('id')
            ->get();

        $issued = Receipt::query()
            ->whereNull('voided_at')
            ->where('type', ReceiptType::AnnualStatement)
            ->where('period_start', $period->from)
            ->where('period_end', $period->to)
            ->get(['constituent_id', 'household_id']);

        $issuedToConstituents = array_values($issued->pluck('constituent_id')->filter()->map(fn (mixed $id): int => (int) $id)->all());
        $issuedToHouseholds = array_values($issued->pluck('household_id')->filter()->map(fn (mixed $id): int => (int) $id)->all());

        $recipients = [];
        $seenHouseholds = [];
        $alreadyIssued = 0;

        foreach ($donors as $donor) {
            $household = $donor->household;

            if ($household !== null && $this->getsJointStatement($household, $issuedToConstituents)) {
                if (isset($seenHouseholds[$household->id])) {
                    continue;
                }

                $seenHouseholds[$household->id] = true;

                if (in_array($household->id, $issuedToHouseholds, true)) {
                    $alreadyIssued++;

                    continue;
                }

                $recipients[] = new ReceiptRecipient(
                    name: $household->name,
                    plan: $this->delivery->planFor($household),
                    householdId: $household->id,
                );

                continue;
            }

            if (in_array($donor->id, $issuedToConstituents, true)) {
                $alreadyIssued++;

                continue;
            }

            $recipients[] = new ReceiptRecipient(
                name: $donor->display_name,
                plan: $this->delivery->planFor($donor),
                constituentId: $donor->id,
            );
        }

        return new ReceiptPreflight($recipients, $alreadyIssued);
    }

    /**
     * A household of two or more is written to jointly, unless one of its
     * members already has a statement of their own for the year. Their gifts
     * would then be stated twice, so the others get their own as well.
     *
     * @param  list<int>  $constituentsWithStatements
     */
    private function getsJointStatement(Household $household, array $constituentsWithStatements): bool
    {
        return $household->members->count() >= 2
            && $household->members->whereIn('id', $constituentsWithStatements)->isEmpty();
    }

    /**
     * @param  Builder<Gift>  $gifts
     */
    private function forGifts(Builder $gifts): ReceiptPreflight
    {
        $recipients = $gifts
            ->with(['donor.primaryEmail', 'donor.addresses', 'donor.household.addresses'])
            ->orderBy('gifts.gift_date')
            ->orderBy('gifts.id')
            ->get()
            ->map(fn (Gift $gift): ReceiptRecipient => new ReceiptRecipient(
                name: $gift->donor->display_name,
                plan: $this->delivery->planFor($gift->donor),
                giftId: $gift->id,
                constituentId: $gift->donor_id,
            ))
            ->all();

        return new ReceiptPreflight(array_values($recipients));
    }
}
