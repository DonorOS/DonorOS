<?php

declare(strict_types=1);

namespace App\Actions\Organization;

use App\Exceptions\InvariantViolationException;
use App\Models\Fund;
use App\Models\OrganizationSetting;
use App\Services\Organization\OrganizationSettingsService;
use Illuminate\Support\Facades\DB;

/**
 * Saves the organization's profile: its name, when its fiscal year starts,
 * and what it means to raise in a year.
 */
final class UpdateOrganizationSettingsAction
{
    public function __construct(
        private readonly OrganizationSettingsService $settings,
    ) {}

    /**
     * @param  int  $fiscalYearStartMonth  1 for January through 12 for December.
     * @param  int|null  $annualGoalCents  In the base currency. Null means no goal is set.
     * @param  Fund|null  $defaultFund  The fund a gift takes when nothing names one. Null means none is set.
     *
     * @throws InvariantViolationException
     */
    public function handle(string $name, int $fiscalYearStartMonth, ?int $annualGoalCents, ?Fund $defaultFund = null): OrganizationSetting
    {
        if (blank($name)) {
            throw new InvariantViolationException('The organization needs a name.');
        }

        if ($fiscalYearStartMonth < 1 || $fiscalYearStartMonth > 12) {
            throw new InvariantViolationException('The fiscal year starts in a month from January to December.');
        }

        if ($annualGoalCents !== null && $annualGoalCents <= 0) {
            throw new InvariantViolationException('The annual goal must be more than zero.');
        }

        if ($defaultFund?->isArchived()) {
            throw new InvariantViolationException("{$defaultFund->name} is archived, so it cannot be the default fund.");
        }

        $settings = DB::transaction(function () use ($name, $fiscalYearStartMonth, $annualGoalCents, $defaultFund): OrganizationSetting {
            $settings = OrganizationSetting::query()->lockForUpdate()->findOrNew(OrganizationSetting::SINGLETON_ID);

            // The key is set by hand: there is one row, and its key is fixed.
            $settings->forceFill([
                'id' => OrganizationSetting::SINGLETON_ID,
                'name' => trim($name),
                'fiscal_year_start_month' => $fiscalYearStartMonth,
                'annual_goal_cents' => $annualGoalCents,
                'default_fund_id' => $defaultFund?->id,
            ])->save();

            return $settings;
        });

        $this->settings->forget();

        return $settings;
    }
}
