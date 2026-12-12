<?php

declare(strict_types=1);

namespace App\Services\Giving;

use App\Enums\RecurringFrequency;
use App\Enums\RecurringPlanStatus;
use App\Models\RecurringPlan;
use App\Services\Giving\Data\SustainerSummary;

/**
 * Figures about recurring plans. A plan is a schedule, not revenue: what it
 * raised is in the gifts it produced.
 */
final class RecurringGivingService
{
    /**
     * The donors giving every month, and what their plans add up to each month.
     */
    public function monthlySustainers(string $currency): SustainerSummary
    {
        $plans = RecurringPlan::query()
            ->where('status', RecurringPlanStatus::Active)
            ->where('frequency', RecurringFrequency::Monthly)
            ->where('currency', $currency);

        return new SustainerSummary(
            currency: $currency,
            count: (clone $plans)->distinct()->count('constituent_id'),
            monthlyCents: (int) $plans->sum('amount_cents'),
        );
    }
}
