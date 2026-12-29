<?php

declare(strict_types=1);

namespace DonorOS\VolunteerHours\Actions;

use App\Enums\ConstituentType;
use App\Exceptions\InvariantViolationException;
use App\Models\Constituent;
use App\Models\User;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use DonorOS\VolunteerHours\Models\Shift;
use Illuminate\Support\Facades\DB;

/**
 * Logs a shift a person worked.
 *
 * Every write of an extension has this shape. Check each rule first, and
 * throw `InvariantViolationException` with words a person may read. Then
 * write in one transaction, and only to the extension's own tables.
 *
 * To change a core record as well, such as to record a gift, call the action
 * in `App\Actions` that the workspace calls. See `RecordMatchReceivedAction`
 * in `extensions/matching_gifts`.
 */
final class LogShiftAction
{
    public const int LONGEST_MINUTES = 24 * 60;

    public const int ACTIVITY_LENGTH = 120;

    /**
     * @throws InvariantViolationException
     */
    public function handle(Constituent $volunteer, DateTimeInterface|string $workedOn, int $minutes, string $activity, ?User $by = null): Shift
    {
        $workedOn = CarbonImmutable::parse($workedOn)->startOfDay();
        $activity = trim($activity);

        if ($volunteer->type !== ConstituentType::Individual) {
            throw new InvariantViolationException('A shift is worked by a person. Log it for whoever worked it.');
        }

        if ($minutes < 1 || $minutes > self::LONGEST_MINUTES) {
            throw new InvariantViolationException('A shift lasts from a minute to a day.');
        }

        if ($workedOn->isFuture()) {
            throw new InvariantViolationException('Log a shift once it has been worked.');
        }

        if ($activity === '' || mb_strlen($activity) > self::ACTIVITY_LENGTH) {
            throw new InvariantViolationException('Say in a few words what was done.');
        }

        return DB::transaction(fn (): Shift => Shift::query()->create([
            'constituent_id' => $volunteer->id,
            'worked_on' => $workedOn,
            'minutes' => $minutes,
            'activity' => $activity,
            'created_by' => $by?->id,
        ]));
    }
}
