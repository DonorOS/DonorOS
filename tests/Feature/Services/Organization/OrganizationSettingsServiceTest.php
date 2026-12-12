<?php

declare(strict_types=1);

use App\Models\OrganizationSetting;
use App\Services\Organization\OrganizationSettingsService;
use Illuminate\Support\Facades\DB;

it('falls back to defaults until settings are saved', function () {
    $settings = app(OrganizationSettingsService::class)->current();

    expect($settings->exists)->toBeFalse()
        ->and($settings->name)->toBe(config('app.name'))
        ->and($settings->fiscal_year_start_month)->toBe(1)
        ->and($settings->annual_goal_cents)->toBeNull()
        ->and($settings->receipt_tax_status)->toBe(OrganizationSetting::STANDARD_TAX_STATUS)
        ->and(app(OrganizationSettingsService::class)->currency())->toBe('USD');
});

it('gives settings saved before the tax status could be worded the standard sentence', function () {
    DB::table('organization_settings')->insert([
        'id' => OrganizationSetting::SINGLETON_ID,
        'name' => 'Riverbend Community Fund',
        'legal_name' => 'Riverbend Community Fund, Inc.',
        'ein' => '123456789',
    ]);

    expect(app(OrganizationSettingsService::class)->current()->taxStatusStatement())
        ->toBe('Riverbend Community Fund, Inc. is exempt from federal income tax under Section 501(c)(3) of the Internal Revenue Code. EIN 12-3456789.');
});

it('follows the calendar year when the fiscal year starts in January', function () {
    $this->travelTo('2026-12-12 10:00:00');
    $service = app(OrganizationSettingsService::class);

    expect([$service->fiscalYear()->from, $service->fiscalYear()->to])->toBe(['2026-01-01', '2026-12-31'])
        ->and([$service->previousFiscalYear()->from, $service->previousFiscalYear()->to])->toBe(['2025-01-01', '2025-12-31'])
        ->and([$service->fiscalYearToDate()->from, $service->fiscalYearToDate()->to])->toBe(['2026-01-01', '2026-12-12'])
        ->and($service->fiscalYearLabel())->toBe('2026');
});

it('spans two calendar years when the fiscal year starts mid-year', function (string $today, array $current, array $previous, string $label) {
    $this->travelTo($today);
    OrganizationSetting::factory()->fiscalYearStartingIn(7)->create();
    $service = app(OrganizationSettingsService::class);

    expect([$service->fiscalYear()->from, $service->fiscalYear()->to])->toBe($current)
        ->and([$service->previousFiscalYear()->from, $service->previousFiscalYear()->to])->toBe($previous)
        ->and($service->fiscalYearLabel())->toBe($label);
})->with([
    'after the year starts' => ['2026-12-12 10:00:00', ['2026-07-01', '2027-06-30'], ['2025-07-01', '2026-06-30'], 'FY 2026–27'],
    'before the year starts' => ['2026-03-01 10:00:00', ['2025-07-01', '2026-06-30'], ['2024-07-01', '2025-06-30'], 'FY 2025–26'],
    'on the first day' => ['2026-07-01 00:00:00', ['2026-07-01', '2027-06-30'], ['2025-07-01', '2026-06-30'], 'FY 2026–27'],
]);
