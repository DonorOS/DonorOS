<?php

declare(strict_types=1);

namespace App\Services\Constituents;

use App\Models\Constituent;
use App\Services\Constituents\Data\ConstituentMatch;
use App\Services\Search\LiteralSearchService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Finds constituents in use while someone types, for fast entry.
 *
 * What is typed is split into words. Each word must appear in the name, an
 * email address, or the household's name, in any order, so "love ada",
 * "lovelace household", and "ada@" all find Ada Lovelace.
 */
final class ConstituentLookupService
{
    public function __construct(
        private readonly LiteralSearchService $literal,
    ) {}

    /**
     * @return Collection<int, ConstituentMatch>
     */
    public function search(string $typed, int $limit = 8): Collection
    {
        $words = preg_split('/\s+/', trim($typed), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        if ($words === []) {
            return new Collection;
        }

        $query = Constituent::query()->active()->with(['household', 'primaryEmail']);

        foreach ($words as $word) {
            $query->where(function (Builder $match) use ($word): void {
                $this->literal->whereContains($match, 'constituents.display_name', $word);
                $this->literal->whereContains($match, 'constituents.sort_name', $word, 'or');
                $match->orWhereHas('emailAddresses', fn (Builder $emails) => $this->literal->whereContains($emails, 'email', $word));
                $match->orWhereHas('household', fn (Builder $household) => $this->literal->whereContains($household, 'name', $word));
            });
        }

        return $query
            ->orderBy('sort_name')
            ->orderBy('id')
            ->limit($limit)
            ->get()
            ->map(fn (Constituent $constituent): ConstituentMatch => new ConstituentMatch(
                id: $constituent->id,
                name: $constituent->display_name,
                detail: collect([$constituent->household?->name, $constituent->primaryEmail?->email])->filter()->join(' · ') ?: null,
            ))
            ->toBase();
    }
}
