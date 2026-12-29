<?php

declare(strict_types=1);

namespace DonorOS\VolunteerHours\Actions;

use DonorOS\VolunteerHours\Models\Shift;
use Illuminate\Support\Facades\DB;

/**
 * Removes a shift that was logged by mistake.
 *
 * An extension may delete its own rows. A core record is never deleted: a
 * gift is reversed, and a constituent is archived, each by the core's own
 * action.
 */
final class RemoveShiftAction
{
    public function handle(Shift $shift): void
    {
        DB::transaction(fn (): ?bool => $shift->delete());
    }
}
