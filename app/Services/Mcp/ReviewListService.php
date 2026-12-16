<?php

declare(strict_types=1);

namespace App\Services\Mcp;

use App\Enums\DuplicateConfidence;
use App\Enums\StewardshipCueType;
use App\Models\Constituent;
use App\Services\Constituents\Data\DuplicatePair;
use App\Services\Constituents\DuplicateConstituentService;
use App\Services\DataHealth\DataHealthCheck;
use App\Services\DataHealth\DataHealthService;
use App\Services\Mcp\Data\Page;
use App\Services\Stewardship\StewardshipCuesService;
use Illuminate\Database\Eloquent\Builder;

/**
 * The lists behind the data health checks and the stewardship cues, a page
 * at a time, for an AI connection. Each is counted and paged in the
 * database, in an order that does not change between pages.
 */
final class ReviewListService
{
    public function __construct(
        private readonly DataHealthService $health,
        private readonly DuplicateConstituentService $duplicates,
        private readonly StewardshipCuesService $cues,
    ) {}

    /**
     * The records a check lists, by name.
     *
     * @return Page<Constituent>
     */
    public function records(DataHealthCheck $check, int $page): Page
    {
        return $this->page($this->health->records($check)->orderBy('constituents.sort_name'), $page);
    }

    /**
     * The likely duplicates, a pair to a row.
     *
     * @return Page<DuplicatePair>
     */
    public function likelyDuplicates(int $page): Page
    {
        $pairs = $this->duplicates->page(DuplicateConfidence::Likely, max(1, $page), Page::PER_PAGE);

        return new Page(collect($pairs->items()), $pairs->total(), max(1, $page));
    }

    /**
     * The donors behind a cue. First-time donors come in the order they
     * have waited, and the others by what they gave, the most first.
     *
     * @return Page<Constituent>
     */
    public function donors(StewardshipCueType $cue, int $page): Page
    {
        $donors = $this->cues->donors($cue);

        return $this->page(
            $cue === StewardshipCueType::FirstTimeDonors ? $donors->orderBy('first_gift_on') : $donors->orderByDesc('period_cents'),
            $page,
        );
    }

    /**
     * @param  Builder<Constituent>  $constituents
     * @return Page<Constituent>
     */
    private function page(Builder $constituents, int $page): Page
    {
        $total = (clone $constituents)->count();

        $items = $constituents
            ->with(['household', 'primaryEmail', 'primaryPhone'])
            ->orderBy('constituents.id')
            ->offset(Page::offset($page))
            ->limit(Page::PER_PAGE)
            ->get();

        return new Page($items->toBase(), $total, max(1, $page));
    }
}
