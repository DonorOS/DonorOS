<?php

declare(strict_types=1);

namespace App\Services\Mcp;

use App\Enums\GiftBatchStatus;
use App\Models\Gift;
use App\Models\GiftBatch;
use App\Services\Mcp\Data\Page;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use stdClass;

/**
 * Reads gifts and batches for an AI connection (RFC 003, section 2).
 */
final class GiftLedgerService
{
    /**
     * Gifts that meet every condition given, the latest first, with the sum
     * of all of them by currency. A posted gift's reversals are entries of
     * their own, with negative amounts.
     *
     * @param  array{donor_id?: int|null, fund_id?: int|null, campaign_id?: int|null, batch_id?: int|null, from?: string|null, to?: string|null, status?: string|null, unacknowledged?: bool, min_amount_cents?: int|null}  $filters
     * @return array{page: Page<Gift>, totals: Collection<string, int>}
     */
    public function gifts(array $filters, int $page): array
    {
        $gifts = Gift::query();

        if ($filters['unacknowledged'] ?? false) {
            $gifts->unacknowledged();
        } else {
            match ($filters['status'] ?? 'posted') {
                'draft' => $gifts->draft(),
                'all' => null,
                default => $gifts->posted(),
            };
        }

        $gifts
            ->when($filters['donor_id'] ?? null, fn (Builder $query, int $id) => $query->where('gifts.donor_id', $id))
            ->when($filters['batch_id'] ?? null, fn (Builder $query, int $id) => $query->where('gifts.batch_id', $id))
            ->when($filters['fund_id'] ?? null, fn (Builder $query, int $id) => $query->whereHas('designations', fn (Builder $designations) => $designations->where('fund_id', $id)))
            ->when($filters['campaign_id'] ?? null, fn (Builder $query, int $id) => $query->whereHas('designations', fn (Builder $designations) => $designations->where('campaign_id', $id)))
            ->when($filters['min_amount_cents'] ?? null, fn (Builder $query, int $cents) => $query->where('gifts.amount_cents', '>=', $cents))
            ->when($filters['from'] ?? null, fn (Builder $query, string $from) => $query->where('gifts.gift_date', '>=', $from))
            ->when($filters['to'] ?? null, fn (Builder $query, string $to) => $query->where('gifts.gift_date', '<=', $to));

        $totals = (clone $gifts)
            ->toBase()
            ->selectRaw('gifts.currency, sum(gifts.amount_cents) as cents')
            ->groupBy('gifts.currency')
            ->orderBy('gifts.currency')
            ->get()
            ->mapWithKeys(fn (stdClass $row): array => [(string) $row->currency => (int) $row->cents]);

        $total = (clone $gifts)->count();

        $items = $gifts
            ->with(['donor', 'designations.fund', 'designations.campaign'])
            ->orderByDesc('gifts.gift_date')
            ->orderByDesc('gifts.id')
            ->offset(Page::offset($page))
            ->limit(Page::PER_PAGE)
            ->get();

        return ['page' => new Page($items->toBase(), $total, max(1, $page)), 'totals' => $totals];
    }

    /**
     * The ids, of those given, of gifts a receipt in force acknowledges or
     * that were acknowledged before they were imported.
     *
     * @param  array<int, int>  $giftIds
     * @return array<int, int>
     */
    public function acknowledgedAmong(array $giftIds): array
    {
        if ($giftIds === []) {
            return [];
        }

        return Gift::query()->acknowledged()->whereKey($giftIds)->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();
    }

    /**
     * Batches, the latest first, each with `gifts_count` and
     * `gifts_sum_amount_cents`.
     *
     * @return Page<GiftBatch>
     */
    public function batches(?GiftBatchStatus $status, int $page): Page
    {
        $batches = GiftBatch::query()->when($status !== null, fn (Builder $query) => $query->where('status', $status));

        $total = (clone $batches)->count();

        $items = $batches
            ->withCount('gifts')
            ->withSum('gifts', 'amount_cents')
            ->orderByDesc('id')
            ->offset(Page::offset($page))
            ->limit(Page::PER_PAGE)
            ->get();

        return new Page($items->toBase(), $total, max(1, $page));
    }

    /**
     * A batch's gifts in the order they were keyed.
     *
     * @return Page<Gift>
     */
    public function batchGifts(GiftBatch $batch, int $page): Page
    {
        $gifts = Gift::query()->where('batch_id', $batch->id);

        $total = (clone $gifts)->count();

        $items = $gifts
            ->with(['donor', 'designations.fund', 'designations.campaign'])
            ->orderBy('id')
            ->offset(Page::offset($page))
            ->limit(Page::PER_PAGE)
            ->get();

        return new Page($items->toBase(), $total, max(1, $page));
    }
}
