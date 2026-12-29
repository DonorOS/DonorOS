<?php

declare(strict_types=1);

namespace DonorOS\VolunteerHours\Listeners;

use App\Events\ConstituentMerged;
use DonorOS\VolunteerHours\Actions\MoveShiftsAction;

/**
 * Two records of one person were merged, so their shifts belong together.
 *
 * The core raises an event once its own work is saved. It carries ids and
 * no names, and a listener that fails is reported without undoing the merge.
 */
final class KeepHoursThroughMerge
{
    public function __construct(private readonly MoveShiftsAction $move) {}

    public function handle(ConstituentMerged $event): void
    {
        $this->move->handle($event->constituentId, $event->mergedConstituentId);
    }
}
