<?php

declare(strict_types=1);

namespace DonorOS\AuthorizeNet\Services;

use App\Enums\RecurringFrequency;
use Carbon\CarbonImmutable;

/**
 * How often a recurring gift is charged, as Authorize.net keeps it.
 *
 * Automated Recurring Billing counts in days or in months from the day of
 * a subscription's first charge. A charge that would fall on a day its
 * month does not have falls on the month's last day, and DonorOS counts
 * the same way.
 */
final class Schedule
{
    /**
     * @return array{length: int, unit: 'days'|'months'}
     */
    public function interval(RecurringFrequency $frequency): array
    {
        return match ($frequency) {
            RecurringFrequency::Weekly => ['length' => 7, 'unit' => 'days'],
            RecurringFrequency::Monthly => ['length' => 1, 'unit' => 'months'],
            RecurringFrequency::Quarterly => ['length' => 3, 'unit' => 'months'],
            RecurringFrequency::Annual => ['length' => 12, 'unit' => 'months'],
        };
    }

    /**
     * The frequency an interval at Authorize.net stands for. Null for one
     * DonorOS has no name for.
     */
    public function frequency(?string $length, ?string $unit): ?RecurringFrequency
    {
        return match ("{$length} {$unit}") {
            '7 days' => RecurringFrequency::Weekly,
            '1 months' => RecurringFrequency::Monthly,
            '3 months' => RecurringFrequency::Quarterly,
            '12 months' => RecurringFrequency::Annual,
            default => null,
        };
    }

    /**
     * The day a number of charges after the given one.
     */
    public function after(CarbonImmutable $day, RecurringFrequency $frequency, int $charges = 1): CarbonImmutable
    {
        $interval = $this->interval($frequency);

        return $interval['unit'] === 'days'
            ? $day->addDays($interval['length'] * $charges)
            : $day->addMonthsNoOverflow($interval['length'] * $charges);
    }

    /**
     * How often, in the words a donor reads before paying.
     */
    public function phrase(RecurringFrequency $frequency): string
    {
        return match ($frequency) {
            RecurringFrequency::Weekly => 'each week',
            RecurringFrequency::Monthly => 'each month',
            RecurringFrequency::Quarterly => 'every three months',
            RecurringFrequency::Annual => 'each year',
        };
    }
}
