<?php

declare(strict_types=1);

namespace App\Services\Organization;

use App\Models\OrganizationSetting;
use App\Services\Giving\Data\Period;
use Carbon\CarbonImmutable;
use DateTimeInterface;

/**
 * Reads the organization's profile and works out its fiscal years.
 */
final class OrganizationSettingsService
{
    private ?OrganizationSetting $settings = null;

    /**
     * The organization's settings. Until someone saves them, they are the
     * defaults: the application's name, a calendar fiscal year, US dollars,
     * and no goal.
     */
    public function current(): OrganizationSetting
    {
        return $this->settings ??= OrganizationSetting::query()->find(OrganizationSetting::SINGLETON_ID)
            ?? new OrganizationSetting(['name' => (string) config('app.name')]);
    }

    /**
     * Drop the settings read earlier in this request, after they change.
     */
    public function forget(): void
    {
        $this->settings = null;
    }

    public function currency(): string
    {
        return $this->current()->currency;
    }

    /**
     * The fiscal year that contains the date, which defaults to today.
     */
    public function fiscalYear(DateTimeInterface|string|null $date = null): Period
    {
        $start = $this->fiscalYearStart($date);

        return Period::between($start, $start->addYear()->subDay());
    }

    /**
     * The fiscal year before the one that contains the date.
     */
    public function previousFiscalYear(DateTimeInterface|string|null $date = null): Period
    {
        $start = $this->fiscalYearStart($date)->subYear();

        return Period::between($start, $start->addYear()->subDay());
    }

    /**
     * From the start of the fiscal year to the date, which defaults to today.
     */
    public function fiscalYearToDate(DateTimeInterface|string|null $date = null): Period
    {
        return Period::between($this->fiscalYearStart($date), $this->day($date));
    }

    /**
     * How the fiscal year that contains the date is written, such as `2026`
     * for a calendar year or `FY 2026–27` otherwise.
     */
    public function fiscalYearLabel(DateTimeInterface|string|null $date = null): string
    {
        $start = $this->fiscalYearStart($date);

        return $start->month === 1
            ? (string) $start->year
            : sprintf('FY %d–%s', $start->year, substr((string) ($start->year + 1), -2));
    }

    private function fiscalYearStart(DateTimeInterface|string|null $date): CarbonImmutable
    {
        $day = $this->day($date);
        $month = $this->current()->fiscal_year_start_month;

        return CarbonImmutable::create($day->month >= $month ? $day->year : $day->year - 1, $month, 1)
            ?? $day->startOfYear();
    }

    private function day(DateTimeInterface|string|null $date): CarbonImmutable
    {
        return ($date === null ? CarbonImmutable::today() : CarbonImmutable::parse($date))->startOfDay();
    }
}
