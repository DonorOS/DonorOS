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
use App\Services\Receipts\Data\ReceiptPreflightPage;
use App\Services\Receipts\Data\ReceiptRecipient;
use Closure;
use Generator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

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
     * How many records are loaded at once, and the most a page reads. A
     * year's donors are read a slice at a time, so a run of a hundred
     * thousand statements needs no more memory than a run of a thousand.
     */
    public const int SLICE = 1_000;

    /**
     * The most gifts, or donors of a year, a run is broken down for before
     * it starts. Each is loaded to see how its receipt would go out, which
     * is a second's work for this many and minutes for a year's statements
     * at a large organization: more than a person waits for in a dialog.
     */
    public const int MOST_BROKEN_DOWN = 5_000;

    public function __construct(
        private readonly ReceiptDeliveryService $delivery,
        private readonly OrganizationSettingsService $settings,
        private readonly int $slice = self::SLICE,
        private readonly int $mostBrokenDown = self::MOST_BROKEN_DOWN,
    ) {}

    /**
     * What a person is shown before a run of a batch starts: its
     * breakdown, unless the run is too large for one.
     */
    public function previewForBatch(GiftBatch $batch): ReceiptPreflight
    {
        return $this->isTooLarge($this->giftsOfBatch($batch)) ? ReceiptPreflight::notBrokenDown() : $this->forBatch($batch);
    }

    /**
     * What a person is shown before a run of every gift still waiting
     * starts.
     */
    public function previewForUnacknowledged(): ReceiptPreflight
    {
        return $this->isTooLarge(Gift::query()->unacknowledged()) ? ReceiptPreflight::notBrokenDown() : $this->forUnacknowledged();
    }

    /**
     * What a person is shown before a run of a year's statements starts.
     */
    public function previewForYear(int $year): ReceiptPreflight
    {
        return $this->isTooLarge($this->donorsOfYear($year)) ? ReceiptPreflight::notBrokenDown() : $this->forYear($year);
    }

    /**
     * A run's recipients a page at a time, in the order the run lists them,
     * from where a listing has reached. A run that lists in more than one
     * job passes the households it has already listed, so that none is
     * written to twice.
     *
     * @param  array{0: string, 1: int}|null  $after  The last record a listing has read, or null to begin.
     * @param  array<int, true>  $listedHouseholds
     * @return Generator<int, ReceiptPreflightPage>
     */
    public function pagesForRun(ReceiptRun $run, ?array $after = null, array $listedHouseholds = []): Generator
    {
        return match ($run->type) {
            ReceiptRunType::Batch => $run->batch === null ? $this->noPages() : $this->pagesOfGifts($this->giftsOfBatch($run->batch), $after),
            ReceiptRunType::Unacknowledged => $this->pagesOfGifts(Gift::query()->unacknowledged(), $after),
            ReceiptRunType::AnnualStatements => $this->pagesOfYear((int) $run->tax_year, $after, $listedHouseholds),
        };
    }

    /**
     * The gifts of a posted batch that have no receipt yet.
     */
    public function forBatch(GiftBatch $batch): ReceiptPreflight
    {
        return $this->whole($this->pagesOfGifts($this->giftsOfBatch($batch)));
    }

    /**
     * Every standing gift that has no receipt yet.
     */
    public function forUnacknowledged(): ReceiptPreflight
    {
        return $this->whole($this->pagesOfGifts(Gift::query()->unacknowledged()));
    }

    /**
     * The statements for a calendar year that have not been issued.
     */
    public function forYear(int $year): ReceiptPreflight
    {
        return $this->whole($this->pagesOfYear($year));
    }

    /**
     * Every page, added up.
     *
     * @param  Generator<int, ReceiptPreflightPage>  $pages
     */
    private function whole(Generator $pages): ReceiptPreflight
    {
        $recipients = [];
        $alreadyIssued = 0;

        foreach ($pages as $page) {
            array_push($recipients, ...$page->recipients);
            $alreadyIssued += $page->alreadyIssued;
        }

        return new ReceiptPreflight($recipients, $alreadyIssued);
    }

    /**
     * @return Generator<int, ReceiptPreflightPage>
     */
    private function noPages(): Generator
    {
        yield from [];
    }

    /**
     * @return Builder<Gift>
     */
    private function giftsOfBatch(GiftBatch $batch): Builder
    {
        return Gift::query()->unacknowledged()->where('gifts.batch_id', $batch->id);
    }

    /**
     * A year's donors by name, a page at a time.
     *
     * @param  array{0: string, 1: int}|null  $after
     * @param  array<int, true>  $listedHouseholds
     * @return Generator<int, ReceiptPreflightPage>
     */
    private function pagesOfYear(int $year, ?array $after = null, array $listedHouseholds = []): Generator
    {
        $period = Period::year($year);

        $issued = Receipt::query()
            ->whereNull('voided_at')
            ->where('type', ReceiptType::AnnualStatement)
            ->where('period_start', $period->from)
            ->where('period_end', $period->to)
            ->toBase()
            ->get(['constituent_id', 'household_id']);

        $issuedToConstituents = $this->idSet($issued->pluck('constituent_id')->all());
        $issuedToHouseholds = $this->idSet($issued->pluck('household_id')->all());
        $seenHouseholds = $listedHouseholds;

        $donors = $this->donorsOfYear($year)->orderBy('sort_name')->orderBy('id');

        if ($after !== null) {
            $donors->whereRaw('(constituents.sort_name, constituents.id) > (?, ?)', $after);
        }

        $load = fn (array $slice): Collection => Constituent::query()
            ->whereKey($slice)
            ->with(['primaryEmail', 'addresses', 'household.addresses', 'household.members.primaryEmail'])
            ->get();

        foreach ($this->inSlices($this->orderedIds($donors), $load) as $slice) {
            $recipients = [];
            $alreadyIssued = 0;

            foreach ($slice as $donor) {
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

            $last = $slice[array_key_last($slice)];

            yield new ReceiptPreflightPage($recipients, $alreadyIssued, [$last->sort_name, $last->id]);
        }
    }

    /**
     * Everyone with a standing gift in the calendar year, in the
     * organization's currency.
     *
     * @return Builder<Constituent>
     */
    private function donorsOfYear(int $year): Builder
    {
        $donorIds = Period::year($year)->constrain(
            Gift::query()->standing()->where('gifts.currency', $this->settings->currency()),
            'gifts.gift_date',
        )->select('gifts.donor_id');

        return Constituent::query()->whereIn('id', $donorIds);
    }

    /**
     * Whether a query finds more records than a run is broken down for.
     * It reads one past that many and stops, so a run of a million costs
     * no more to ask about than a run of a few thousand.
     *
     * @param  Builder<Constituent>|Builder<Gift>  $records
     */
    private function isTooLarge(Builder $records): bool
    {
        $few = $records->toBase()->select($records->getModel()->getQualifiedKeyName())->limit($this->mostBrokenDown + 1);

        return DB::query()->fromSub($few, 'few')->count() > $this->mostBrokenDown;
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
     * Gifts by date, a page at a time.
     *
     * @param  Builder<Gift>  $gifts
     * @param  array{0: string, 1: int}|null  $after
     * @return Generator<int, ReceiptPreflightPage>
     */
    private function pagesOfGifts(Builder $gifts, ?array $after = null): Generator
    {
        $gifts->orderBy('gifts.gift_date')->orderBy('gifts.id');

        if ($after !== null) {
            $gifts->whereRaw('(gifts.gift_date, gifts.id) > (?, ?)', $after);
        }

        $load = fn (array $slice): Collection => Gift::query()
            ->whereKey($slice)
            ->with(['donor.primaryEmail', 'donor.addresses', 'donor.household.addresses'])
            ->get();

        foreach ($this->inSlices($this->orderedIds($gifts), $load) as $slice) {
            $recipients = [];

            foreach ($slice as $gift) {
                $recipients[] = new ReceiptRecipient(
                    name: $gift->donor->display_name,
                    plan: $this->delivery->planFor($gift->donor),
                    giftId: $gift->id,
                    constituentId: $gift->donor_id,
                );
            }

            $last = $slice[array_key_last($slice)];

            yield new ReceiptPreflightPage($recipients, 0, [$last->gift_date->toDateString(), $last->id]);
        }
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
     * Records in the order of their ids, a slice at a time, loaded with the
     * relations each slice's loader asks for. A slice none of whose records
     * is still on file is passed over.
     *
     * @template TModel of Model
     *
     * @param  list<int>  $ids
     * @param  Closure(list<int>): Collection<int, TModel>  $load
     * @return Generator<int, non-empty-list<TModel>>
     */
    private function inSlices(array $ids, Closure $load): Generator
    {
        foreach (array_chunk($ids, max(1, $this->slice)) as $slice) {
            $records = $load($slice)->keyBy(fn (Model $record): int => (int) $record->getKey());
            $found = [];

            foreach ($slice as $id) {
                $record = $records->get($id);

                if ($record !== null) {
                    $found[] = $record;
                }
            }

            if ($found !== []) {
                yield $found;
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
