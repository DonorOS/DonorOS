<?php

declare(strict_types=1);

namespace App\Services\Dashboard;

use App\Enums\GiftEntryType;
use App\Models\Gift;
use App\Services\Dashboard\Data\HomeKpis;
use App\Services\Giving\DonorRetentionService;
use App\Services\Giving\RecurringGivingService;
use App\Services\Giving\RevenueService;
use App\Services\Money\MoneyService;
use App\Services\Organization\OrganizationSettingsService;
use Illuminate\Database\Eloquent\Collection;

/**
 * Gathers what the Home page shows from the giving services. It adds no
 * rules of its own: revenue, retention, and sustainers are each computed by
 * the service that owns them.
 */
final class HomeDashboardService
{
    public function __construct(
        private readonly RevenueService $revenue,
        private readonly DonorRetentionService $retention,
        private readonly RecurringGivingService $recurring,
        private readonly OrganizationSettingsService $organization,
        private readonly MoneyService $money,
    ) {}

    public function kpis(): HomeKpis
    {
        $currency = $this->organization->currency();
        $goalCents = $this->organization->current()->annual_goal_cents;

        $raisedCents = (int) $this->revenue->total($this->organization->fiscalYearToDate())->get($currency, 0);
        $retention = $this->retention->retained($this->organization->previousFiscalYear(), $this->organization->fiscalYear());
        $sustainers = $this->recurring->monthlySustainers($currency);

        return new HomeKpis(
            currency: $currency,
            yearLabel: $this->organization->fiscalYearLabel(),
            raisedCents: $raisedCents,
            goalCents: $goalCents,
            goalPercent: $goalCents === null ? null : $this->money->percentOf($raisedCents, $goalCents),
            retentionPercent: $retention->previousDonors === 0
                ? null
                : intdiv($retention->retainedDonors * 100 + intdiv($retention->previousDonors, 2), $retention->previousDonors),
            retainedDonors: $retention->retainedDonors,
            previousDonors: $retention->previousDonors,
            sustainerCount: $sustainers->count,
            sustainerMonthlyCents: $sustainers->monthlyCents,
            unacknowledgedCount: Gift::query()->unacknowledged()->count(),
        );
    }

    /**
     * The latest posted gifts, newest first. Reversals are left out.
     *
     * @return Collection<int, Gift>
     */
    public function recentGifts(int $limit = 8): Collection
    {
        return Gift::query()
            ->posted()
            ->where('entry_type', GiftEntryType::Gift)
            ->with(['donor', 'designations.fund', 'designations.campaign', 'softCredits.constituent'])
            ->orderByDesc('gift_date')
            ->orderByDesc('id')
            ->limit($limit)
            ->get();
    }
}
