<?php

declare(strict_types=1);

namespace App\Services\Mcp;

use App\Enums\GiftStatus;
use App\Models\Constituent;
use App\Models\GiftDesignation;
use App\Services\Giving\Data\LapsedDonor;
use App\Services\Giving\Data\Period;
use App\Services\Giving\LybuntService;
use App\Services\Mcp\Data\Page;
use App\Services\Organization\OrganizationSettingsService;
use App\Services\Views\OperationalViewService;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use stdClass;

/**
 * Donors who gave before and have not given since (RFC 003, section 2).
 *
 * LYBUNT: gave Last Year But Unfortunately Not This year, by fiscal year.
 * SYBUNT: gave Some Year But Unfortunately Not This year, nor last year.
 * Both read hard credit in the organization's currency, as the LYBUNT view
 * under Views & Reports does, and leave out archived constituents.
 */
final class LapsedDonorService
{
    /**
     * A donor whose giving in the reference period reached this is a major
     * donor, as the Major Donors view counts one.
     */
    public const int MAJOR_CENTS = OperationalViewService::MAJOR_DONOR_CENTS;

    /**
     * A donor whose giving in the reference period reached this, and not
     * the major donor line, is a mid-level donor.
     */
    public const int MID_LEVEL_CENTS = 25_000;

    public function __construct(
        private readonly OrganizationSettingsService $organization,
        private readonly LybuntService $lybunt,
    ) {}

    /**
     * The period a donor gave in, and the period they have not given in since.
     *
     * @return array{reference: Period, since: Period}
     */
    public function periods(string $kind): array
    {
        $previous = $this->organization->previousFiscalYear();
        $current = $this->organization->fiscalYear();

        return $kind === 'sybunt'
            ? ['reference' => Period::before((string) $previous->from), 'since' => Period::between((string) $previous->from, (string) $current->to)]
            : ['reference' => $previous, 'since' => $current];
    }

    /**
     * Lapsed donors, largest giving in the reference period first, with
     * what all of them gave then.
     *
     * @return array{page: Page<array{donor: Constituent, lapsed: LapsedDonor}>, total_cents: int}
     */
    public function find(string $kind, ?int $minCents, ?int $fundId, int $page): array
    {
        ['reference' => $reference, 'since' => $since] = $this->periods($kind);
        $currency = $this->organization->currency();

        // Filtered, counted, summed, sorted, and paged in the database: only the page's donors are loaded.
        $lapsed = $this->lybunt->lapsedQuery($reference, $since)
            ->where('currency', $currency)
            ->whereIn('donor_id', Constituent::query()->active()->select('id'))
            ->when($minCents !== null, fn (QueryBuilder $query): QueryBuilder => $query->where('cents', '>=', $minCents))
            ->when($fundId !== null, fn (QueryBuilder $query): QueryBuilder => $query->whereIn('donor_id', $this->donorsOfFund((int) $fundId, $reference, $currency)));

        $totals = (clone $lapsed)->selectRaw('count(*) as donors, coalesce(sum(cents), 0) as cents')->first();

        $slice = (clone $lapsed)
            ->orderByDesc('cents')
            ->orderBy('donor_id')
            ->offset(Page::offset($page))
            ->limit(Page::PER_PAGE)
            ->get()
            ->map(fn (stdClass $row): LapsedDonor => LapsedDonor::fromRow($row));

        $donors = Constituent::query()
            ->with(['primaryEmail', 'primaryPhone', 'household'])
            ->whereKey($slice->map(fn (LapsedDonor $donor): int => $donor->constituentId)->all())
            ->get()
            ->keyBy('id');

        /** @var Collection<int, array{donor: Constituent, lapsed: LapsedDonor}> $items */
        $items = $slice
            ->filter(fn (LapsedDonor $donor): bool => $donors->has($donor->constituentId))
            ->map(fn (LapsedDonor $donor): array => ['donor' => $donors->get($donor->constituentId), 'lapsed' => $donor])
            ->values();

        return [
            'page' => new Page($items, (int) ($totals->donors ?? 0), max(1, $page)),
            'total_cents' => (int) ($totals->cents ?? 0),
        ];
    }

    /**
     * How a donor's giving in the reference period is described.
     */
    public static function tier(int $cents): string
    {
        return match (true) {
            $cents >= self::MAJOR_CENTS => 'major',
            $cents >= self::MID_LEVEL_CENTS => 'mid-level',
            default => 'annual',
        };
    }

    /**
     * The ids of the donors whose posted gifts in the period gave more
     * than nothing to the fund, as a query.
     */
    private function donorsOfFund(int $fundId, Period $period, string $currency): QueryBuilder
    {
        $designations = GiftDesignation::query()
            ->join('gifts', 'gifts.id', '=', 'gift_designations.gift_id')
            ->where('gifts.status', GiftStatus::Posted)
            ->where('gifts.currency', $currency)
            ->where('gift_designations.fund_id', $fundId);

        return $period->constrain($designations, 'gifts.gift_date')
            ->toBase()
            ->select('gifts.donor_id')
            ->groupBy('gifts.donor_id')
            ->havingRaw('sum(gift_designations.amount_cents) > 0');
    }
}
