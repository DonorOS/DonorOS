<?php

declare(strict_types=1);

use App\Filament\Pages\Settings;
use App\Livewire\HomeFigures;
use App\Models\Constituent;
use App\Models\Fund;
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
        'receipt_tax_status' => OrganizationSetting::STANDARD_TAX_STATUS,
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

    Livewire::withoutLazyLoading()->test(HomeFigures::class)->assertSeeInOrder(['FY 2026–27 revenue', '$75,000', '25% of the $300,000 goal']);
});

it('clears the goal when the field is left blank', function () {
    OrganizationSetting::factory()->withGoal(30_000_000)->create();

    openSettings()->fillForm(['annual_goal' => ''])->call('save')->assertHasNoErrors();

    expect(OrganizationSetting::query()->sole()->annual_goal_cents)->toBeNull();

    Livewire::withoutLazyLoading()->test(HomeFigures::class)->assertSee('Set an annual goal');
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

it('shows the saved tax identity, with the EIN as it is written', function () {
    $fund = Fund::factory()->create(['name' => 'General Fund']);
    organizationReadyForReceipts(default_fund_id: $fund->id);

    openSettings()
        ->assertSchemaStateSet([
            'default_fund_id' => $fund->id,
            'legal_name' => 'Riverbend Community Fund, Inc.',
            'ein' => '12-3456789',
            'address_line1' => '200 Mill Street',
            'city' => 'Riverbend',
            'region' => 'OH',
            'postal_code' => '45202',
            'contact_email' => 'giving@riverbend.example',
            'signer_name' => 'Jordan Ellis',
            'signer_title' => 'Executive Director',
        ])
        ->assertDontSeeHtml('data-receipt-readiness');
});

it('saves what receipts say about the organization, and the default fund', function () {
    $fund = Fund::factory()->create(['name' => 'General Fund']);

    openSettings()
        ->assertSeeHtml('data-receipt-readiness')
        ->fillForm([
            'name' => 'Riverbend Community Fund',
            'default_fund_id' => $fund->id,
            'legal_name' => 'Riverbend Community Fund, Inc.',
            'ein' => '12-3456789',
            'address_line1' => '200 Mill Street',
            'city' => 'Riverbend',
            'region' => 'OH',
            'postal_code' => '45202',
            'contact_email' => 'giving@riverbend.example',
            'contact_phone' => '(513) 555-0100',
            'signer_name' => 'Jordan Ellis',
            'signer_title' => 'Executive Director',
            'receipt_tax_status' => '{legal_name} is a church exempt from federal income tax. EIN {ein}.',
            'receipt_closing' => 'With thanks for all you make possible.',
        ])
        ->call('save')
        ->assertHasNoErrors()
        ->assertNotified('Settings saved')
        ->assertDontSeeHtml('data-receipt-readiness');

    $this->assertDatabaseHas('organization_settings', [
        'name' => 'Riverbend Community Fund',
        'default_fund_id' => $fund->id,
        'legal_name' => 'Riverbend Community Fund, Inc.',
        'ein' => '123456789',
        'address_line1' => '200 Mill Street',
        'city' => 'Riverbend',
        'region' => 'OH',
        'postal_code' => '45202',
        'contact_email' => 'giving@riverbend.example',
        'contact_phone' => '(513) 555-0100',
        'receipt_tax_status' => '{legal_name} is a church exempt from federal income tax. EIN {ein}.',
        'receipt_disclosure' => null,
        'signer_name' => 'Jordan Ellis',
        'signer_title' => 'Executive Director',
        'receipt_closing' => 'With thanks for all you make possible.',
    ]);
});

it('goes back to the standard tax status when the wording is cleared, and shows it', function () {
    organizationReadyForReceipts(receipt_tax_status: '{legal_name} is a registered charity, number 1187654.');

    openSettings()
        ->assertSchemaStateSet(['receipt_tax_status' => '{legal_name} is a registered charity, number 1187654.'])
        ->fillForm(['receipt_tax_status' => ''])
        ->call('save')
        ->assertNotified('Settings saved')
        ->assertSchemaStateSet(['receipt_tax_status' => OrganizationSetting::STANDARD_TAX_STATUS]);

    $this->assertDatabaseHas('organization_settings', ['receipt_tax_status' => OrganizationSetting::STANDARD_TAX_STATUS]);
});

it('refuses an EIN that does not have nine digits', function () {
    organizationReadyForReceipts();

    openSettings()
        ->fillForm(['ein' => '12-34567'])
        ->call('save')
        ->assertHasFormErrors(['ein']);

    $this->assertDatabaseHas('organization_settings', ['ein' => '123456789']);
});

it('keeps the organization profile as it was when the tax identity is refused', function () {
    organizationReadyForReceipts();

    openSettings()
        ->fillForm(['name' => 'Renamed Fund', 'contact_email' => 'giving@riverbend'])
        ->call('save')
        ->assertNotified('The contact email is not a valid email address.');

    $this->assertDatabaseHas('organization_settings', ['name' => 'Riverbend Community Fund', 'contact_email' => 'giving@riverbend.example']);
});
