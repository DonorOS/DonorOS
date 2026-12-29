<?php

declare(strict_types=1);

namespace DonorOS\MatchingGifts\Actions;

use DonorOS\MatchingGifts\Models\GiftMatch;
use Illuminate\Support\Facades\DB;

/**
 * When two records of one employer are merged, point its matches at the
 * record that was kept.
 */
final class FollowMergedEmployerAction
{
    /**
     * @return int How many matches moved.
     */
    public function handle(int $keptId, int $mergedId): int
    {
        return DB::transaction(fn (): int => GiftMatch::query()
            ->where('employer_id', $mergedId)
            ->update(['employer_id' => $keptId]));
    }
}
