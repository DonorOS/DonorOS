<?php

declare(strict_types=1);

namespace DonorOS\VolunteerHours\Actions;

use DonorOS\VolunteerHours\Models\Shift;
use Illuminate\Support\Facades\DB;

/**
 * Moves every shift from one record of a person to another.
 */
final class MoveShiftsAction
{
    /**
     * @return int How many moved.
     */
    public function handle(int $toConstituentId, int $fromConstituentId): int
    {
        return DB::transaction(fn (): int => Shift::query()
            ->where('constituent_id', $fromConstituentId)
            ->update(['constituent_id' => $toConstituentId]));
    }
}
