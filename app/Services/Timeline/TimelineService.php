<?php

declare(strict_types=1);

namespace App\Services\Timeline;

use App\Enums\ProfileScope;
use App\Enums\TimelineEntryType;
use App\Enums\TimelineFilter;
use App\Models\Constituent;
use App\Models\Gift;
use App\Models\Interaction;
use App\Models\SoftCredit;
use App\Services\Timeline\Data\Timeline;
use App\Services\Timeline\Data\TimelineEntry;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;

/**
 * Builds the timeline on a constituent's profile: their gifts, the gifts
 * they are soft-credited for, and the interactions about them.
 *
 * In the household scope the timeline covers every member. A gift appears
 * once however many members it touches: a member's own gift is a gift, and
 * it is not repeated as a soft credit to their spouse.
 */
final class TimelineService
{
    public function for(
        Constituent $constituent,
        ProfileScope $scope = ProfileScope::Individual,
        TimelineFilter $filter = TimelineFilter::All,
        int $limit = 25,
    ): Timeline {
        $memberIds = $this->memberIds($constituent, $scope);

        /** @var Collection<int, TimelineEntry> $entries */
        $entries = new Collection;

        if ($filter === TimelineFilter::All || $filter === TimelineFilter::Gifts) {
            $entries = $entries->concat($this->gifts($memberIds, $limit));
        }

        if ($filter === TimelineFilter::All || $filter === TimelineFilter::SoftCredits) {
            $entries = $entries->concat($this->softCredits($memberIds, $limit));
        }

        if ($filter === TimelineFilter::All || $filter === TimelineFilter::Interactions) {
            $entries = $entries->concat($this->interactions($constituent, $memberIds, $limit));
        }

        $sorted = $entries
            ->sort(fn (TimelineEntry $a, TimelineEntry $b): int => [$b->at, $b->key] <=> [$a->at, $a->key])
            ->values();

        return new Timeline($sorted->take($limit), $sorted->count() > $limit);
    }

    /**
     * The constituents the timeline covers.
     *
     * @return list<int>
     */
    private function memberIds(Constituent $constituent, ProfileScope $scope): array
    {
        if ($scope === ProfileScope::Individual || $constituent->household_id === null) {
            return [$constituent->id];
        }

        return array_values(Constituent::query()
            ->where('household_id', $constituent->household_id)
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all());
    }

    /**
     * Ledger entries the members made, reversals included.
     *
     * @param  list<int>  $memberIds
     * @return Collection<int, TimelineEntry>
     */
    private function gifts(array $memberIds, int $limit): Collection
    {
        return Gift::query()
            ->posted()
            ->whereIn('donor_id', $memberIds)
            ->with(['donor', 'designations.fund', 'designations.campaign', 'softCredits.constituent', 'tribute', 'reverses'])
            ->orderByDesc('gift_date')
            ->orderByDesc('id')
            ->limit($limit + 1)
            ->get()
            ->map(fn (Gift $gift): TimelineEntry => new TimelineEntry(
                type: TimelineEntryType::Gift,
                key: sprintf('gift-%012d', $gift->id),
                at: $gift->gift_date->startOfDay(),
                gift: $gift,
            ))
            ->toBase();
    }

    /**
     * Gifts other people made for which a member is recognized, one entry
     * for each gift.
     *
     * @param  list<int>  $memberIds
     * @return Collection<int, TimelineEntry>
     */
    private function softCredits(array $memberIds, int $limit): Collection
    {
        $credits = SoftCredit::query()
            ->select('soft_credits.*')
            ->join('gifts', 'gifts.id', '=', 'soft_credits.gift_id')
            ->where('gifts.status', 'posted')
            ->whereIn('soft_credits.constituent_id', $memberIds)
            ->whereNotIn('gifts.donor_id', $memberIds)
            ->with(['constituent', 'gift.donor', 'gift.designations.fund', 'gift.designations.campaign'])
            ->orderByDesc('gifts.gift_date')
            ->orderByDesc('gifts.id')
            ->limit(($limit + 1) * max(1, count($memberIds)))
            ->get();

        return $credits
            ->groupBy('gift_id')
            ->map(function (EloquentCollection $credits): TimelineEntry {
                /** @var SoftCredit $first */
                $first = $credits->first();
                $gift = $first->gift;
                $total = (int) $credits->sum('amount_cents');

                return new TimelineEntry(
                    type: TimelineEntryType::SoftCredit,
                    key: sprintf('soft-%012d', $gift->id),
                    at: $gift->gift_date->startOfDay(),
                    gift: $gift,
                    softCredits: $credits->toBase(),
                    creditedCents: abs($total) > abs($gift->amount_cents) ? $gift->amount_cents : $total,
                );
            })
            ->values()
            ->toBase();
    }

    /**
     * Interactions about a member, about the household, or about a gift a
     * member made.
     *
     * @param  list<int>  $memberIds
     * @return Collection<int, TimelineEntry>
     */
    private function interactions(Constituent $constituent, array $memberIds, int $limit): Collection
    {
        return Interaction::query()
            ->where(function (Builder $query) use ($constituent, $memberIds): void {
                $query->whereIn('constituent_id', $memberIds)
                    ->orWhereIn('gift_id', Gift::query()->whereIn('donor_id', $memberIds)->select('id'));

                if ($constituent->household_id !== null) {
                    $query->orWhere('household_id', $constituent->household_id);
                }
            })
            ->with(['author', 'assignee', 'constituent', 'gift'])
            ->orderByRaw('coalesce(occurred_at, created_at) desc')
            ->orderByDesc('id')
            ->limit($limit + 1)
            ->get()
            ->map(fn (Interaction $interaction): TimelineEntry => new TimelineEntry(
                type: TimelineEntryType::Interaction,
                key: sprintf('note-%012d', $interaction->id),
                at: CarbonImmutable::parse($interaction->occurred_at ?? $interaction->created_at ?? CarbonImmutable::now()),
                interaction: $interaction,
            ))
            ->toBase();
    }
}
