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
use Closure;
use Generator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;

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
    /**
     * How many records are loaded at once. A year's donors are read a
     * slice at a time, so a run of a hundred thousand statements needs
     * no more memory than a run of a thousand.
     */
    private const int SLICE = 1_000;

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

        $issued = Receipt::query()
            ->whereNull('voided_at')
            ->where('type', ReceiptType::AnnualStatement)
            ->where('period_start', $period->from)
            ->where('period_end', $period->to)
            ->toBase()
            ->get(['constituent_id', 'household_id']);

        $issuedToConstituents = $this->idSet($issued->pluck('constituent_id')->all());
        $issuedToHouseholds = $this->idSet($issued->pluck('household_id')->all());

        $recipients = [];
        $seenHouseholds = [];
        $alreadyIssued = 0;

        $ids = $this->orderedIds(Constituent::query()->whereIn('id', $donorIds)->orderBy('sort_name')->orderBy('id'));
        $load = fn (array $slice): Collection => Constituent::query()
            ->whereKey($slice)
            ->with(['primaryEmail', 'addresses', 'household.addresses', 'household.members.primaryEmail'])
            ->get();

        foreach ($this->inSlices($ids, $load) as $donor) {
            $household = $donor->household;

            if ($household !== null && $this->getsJointStatement($household, $issuedToConstituents)) {
                if (isset($seenHouseholds[$household->id])) {
                    continue;
                }

                $seenHouseholds[$household->id] = true;

                if (isset($issuedToHouseholds[$household->id])) {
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

            if (isset($issuedToConstituents[$donor->id])) {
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
     * @param  array<int, true>  $constituentsWithStatements
     */
    private function getsJointStatement(Household $household, array $constituentsWithStatements): bool
    {
        return $household->members->count() >= 2
            && ! $household->members->contains(fn (Constituent $member): bool => isset($constituentsWithStatements[$member->id]));
    }

    /**
     * @param  Builder<Gift>  $gifts
     */
    private function forGifts(Builder $gifts): ReceiptPreflight
    {
        $recipients = [];
        $ids = $this->orderedIds($gifts->orderBy('gifts.gift_date')->orderBy('gifts.id'));
        $load = fn (array $slice): Collection => Gift::query()
            ->whereKey($slice)
            ->with(['donor.primaryEmail', 'donor.addresses', 'donor.household.addresses'])
            ->get();

        foreach ($this->inSlices($ids, $load) as $gift) {
            $recipients[] = new ReceiptRecipient(
                name: $gift->donor->display_name,
                plan: $this->delivery->planFor($gift->donor),
                giftId: $gift->id,
                constituentId: $gift->donor_id,
            );
        }

        return new ReceiptPreflight($recipients);
    }

    /**
     * The ids of a query's records, in its order.
     *
     * @param  Builder<Constituent>|Builder<Gift>  $query
     * @return list<int>
     */
    private function orderedIds(Builder $query): array
    {
        return array_values($query->toBase()->pluck($query->getModel()->getQualifiedKeyName())->map(fn (mixed $id): int => (int) $id)->all());
    }

    /**
     * Records in the order of their ids, loaded a slice at a time with the
     * relations each slice's loader asks for.
     *
     * @template TModel of Model
     *
     * @param  list<int>  $ids
     * @param  Closure(list<int>): Collection<int, TModel>  $load
     * @return Generator<int, TModel>
     */
    private function inSlices(array $ids, Closure $load): Generator
    {
        foreach (array_chunk($ids, self::SLICE) as $slice) {
            $records = $load($slice)->keyBy(fn (Model $record): int => (int) $record->getKey());

            foreach ($slice as $id) {
                $record = $records->get($id);

                if ($record !== null) {
                    yield $record;
                }
            }
        }
    }

    /**
     * @param  array<int, mixed>  $ids
     * @return array<int, true>
     */
    private function idSet(array $ids): array
    {
        $set = [];

        foreach ($ids as $id) {
            if ($id !== null) {
                $set[(int) $id] = true;
            }
        }

        return $set;
    }
}
