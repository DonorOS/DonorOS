<?php

declare(strict_types=1);

namespace DonorOS\MatchingGifts\Services;

use DonorOS\MatchingGifts\Enums\MatchStatus;
use DonorOS\MatchingGifts\Models\GiftMatch;
use Illuminate\Database\Eloquent\Builder;

/**
 * Reads the matches: what a screen lists, and what is still awaited.
 */
final class MatchService
{
    /**
     * Every match with what a list shows of it, loaded once: the donor's
     * gift and its donor, the employer, and the gift that arrived.
     *
     * @return Builder<GiftMatch>
     */
    public function listed(): Builder
    {
        return GiftMatch::query()->with(['gift.donor', 'gift.designations', 'employer', 'receivedGift']);
    }

    /**
     * What is still awaited, kept apart by currency: amounts in different
     * currencies are never added together.
     *
     * @return array{count: int, totals: array<string, int>}
     */
    public function awaited(): array
    {
        /** @var array<string, int> $totals */
        $totals = GiftMatch::query()
            ->open()
            ->toBase()
            ->selectRaw('currency, sum(amount_cents) as total_cents')
            ->groupBy('currency')
            ->orderBy('currency')
            ->pluck('total_cents', 'currency')
            ->map(fn (mixed $cents): int => (int) $cents)
            ->all();

        return [
            'count' => GiftMatch::query()->open()->count(),
            'totals' => $totals,
        ];
    }

    /**
     * @return Builder<GiftMatch>
     */
    public function withStatus(?MatchStatus $status): Builder
    {
        return $this->listed()->when($status !== null, fn (Builder $query) => $query->where('status', $status));
    }
}
