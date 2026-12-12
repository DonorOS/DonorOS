<?php

declare(strict_types=1);

use App\Actions\Organization\UpdateOrganizationSettingsAction;
use App\Exceptions\InvariantViolationException;
use App\Models\OrganizationSetting;
use App\Services\Organization\OrganizationSettingsService;

it('saves the organization profile', function () {
    app(UpdateOrganizationSettingsAction::class)->handle('  Cedar Hollow Community Center ', 7, 30_000_000);

    $this->assertDatabaseHas('organization_settings', [
        'id' => OrganizationSetting::SINGLETON_ID,
        'name' => 'Cedar Hollow Community Center',
        'fiscal_year_start_month' => 7,
        'annual_goal_cents' => 30_000_000,
        'currency' => 'USD',
    ]);
});

it('keeps one row however many times it is saved', function () {
    $action = app(UpdateOrganizationSettingsAction::class);

    $action->handle('First name', 1, 10_000_000);
    $action->handle('Second name', 4, null);

    expect(OrganizationSetting::query()->count())->toBe(1)
        ->and(OrganizationSetting::query()->sole()->only(['name', 'fiscal_year_start_month', 'annual_goal_cents']))
        ->toBe(['name' => 'Second name', 'fiscal_year_start_month' => 4, 'annual_goal_cents' => null]);
});

it('is read back by the settings service at once', function () {
    $service = app(OrganizationSettingsService::class);
    $service->current();

    app(UpdateOrganizationSettingsAction::class)->handle('Cedar Hollow', 1, 25_000_000);

    expect($service->current()->annual_goal_cents)->toBe(25_000_000);
});

it('refuses settings that make no sense', function (string $name, int $month, ?int $goalCents, string $message) {
    expect(fn () => app(UpdateOrganizationSettingsAction::class)->handle($name, $month, $goalCents))
        ->toThrow(InvariantViolationException::class, $message);

    $this->assertDatabaseCount('organization_settings', 0);
})->with([
    'no name' => ['  ', 1, null, 'The organization needs a name.'],
    'month zero' => ['Cedar Hollow', 0, null, 'The fiscal year starts in a month from January to December.'],
    'month thirteen' => ['Cedar Hollow', 13, null, 'The fiscal year starts in a month from January to December.'],
    'a goal of zero' => ['Cedar Hollow', 1, 0, 'The annual goal must be more than zero.'],
]);
