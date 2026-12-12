<?php

declare(strict_types=1);

use App\Filament\Pages\Home;
use App\Filament\Pages\Settings;
use App\Models\Constituent;
use App\Models\OrganizationSetting;
use App\Models\User;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/**
 * The Settings page, opened by a signed-in member of staff.
 */
function openSettings(): Testable
{
    return Livewire::actingAs(User::factory()->create())->test(Settings::class);
}

it('starts from the defaults until settings are saved', function () {
    openSettings()->assertSchemaStateSet([
        'name' => config('app.name'),
        'fiscal_year_start_month' => 1,
        'annual_goal' => null,
    ]);
});

it('shows the saved organization profile', function () {
    OrganizationSetting::factory()->fiscalYearStartingIn(7)->withGoal(30_000_000)->create(['name' => 'Cedar Hollow Community Center']);

    openSettings()->assertSchemaStateSet([
        'name' => 'Cedar Hollow Community Center',
        'fiscal_year_start_month' => 7,
        'annual_goal' => '300000.00',
    ]);
});

it('saves the organization profile, and the Home page measures against the new goal', function () {
    $this->travelTo('2026-12-12 10:00:00');
    recordGift(Constituent::factory()->create(), 7_500_000, giftDate: '2026-08-01');

    openSettings()
        ->fillForm(['name' => 'Cedar Hollow Community Center', 'fiscal_year_start_month' => 7, 'annual_goal' => '300,000'])
        ->call('save')
        ->assertHasNoErrors()
        ->assertNotified('Settings saved');

    $this->assertDatabaseHas('organization_settings', [
        'name' => 'Cedar Hollow Community Center',
        'fiscal_year_start_month' => 7,
        'annual_goal_cents' => 30_000_000,
    ]);

    Livewire::test(Home::class)->assertSeeInOrder(['FY 2026–27 revenue', '$75,000', '25% of the $300,000 goal']);
});

it('clears the goal when the field is left blank', function () {
    OrganizationSetting::factory()->withGoal(30_000_000)->create();

    openSettings()->fillForm(['annual_goal' => ''])->call('save')->assertHasNoErrors();

    expect(OrganizationSetting::query()->sole()->annual_goal_cents)->toBeNull();

    Livewire::test(Home::class)->assertSee('Set an annual goal');
});

it('refuses settings that are incomplete or not money', function (array $data, array $errors) {
    openSettings()->fillForm($data)->call('save')->assertHasFormErrors($errors);

    $this->assertDatabaseCount('organization_settings', 0);
})->with([
    'no name' => [['name' => ''], ['name' => 'required']],
    'a goal in words' => [['annual_goal' => 'lots'], ['annual_goal']],
    'a month that does not exist' => [['fiscal_year_start_month' => 13], ['fiscal_year_start_month']],
]);

it('says why a goal of zero is refused', function () {
    openSettings()
        ->fillForm(['annual_goal' => '0'])
        ->call('save')
        ->assertNotified('The annual goal must be more than zero.');

    $this->assertDatabaseCount('organization_settings', 0);
});
