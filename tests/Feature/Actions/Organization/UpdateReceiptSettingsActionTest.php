<?php

declare(strict_types=1);

use App\Actions\Organization\Data\ReceiptSettingsData;
use App\Actions\Organization\UpdateReceiptSettingsAction;
use App\Exceptions\InvariantViolationException;
use App\Models\OrganizationSetting;
use App\Services\Organization\OrganizationSettingsService;

it('saves what a receipt says about the organization, tidied', function () {
    OrganizationSetting::factory()->create(['name' => 'Riverbend Community Fund']);

    app(UpdateReceiptSettingsAction::class)->handle(new ReceiptSettingsData(
        legalName: '  Riverbend Community Fund, Inc. ',
        ein: '12-3456789',
        addressLine1: '200 Mill Street',
        city: 'Riverbend',
        region: 'OH',
        postalCode: '45202',
        country: 'us',
        contactEmail: 'Giving@Riverbend.example',
        contactPhone: '(513) 555-0100',
        taxStatus: "  {legal_name} is a social welfare organization under Section 501(c)(4) of the Internal Revenue Code. EIN {ein}.\n",
        disclosure: '   ',
        signerName: 'Jordan Ellis',
        signerTitle: 'Executive Director',
        closing: 'With thanks.',
    ));

    $this->assertDatabaseHas('organization_settings', [
        'name' => 'Riverbend Community Fund',
        'legal_name' => 'Riverbend Community Fund, Inc.',
        'ein' => '123456789',
        'address_line1' => '200 Mill Street',
        'address_line2' => null,
        'city' => 'Riverbend',
        'region' => 'OH',
        'postal_code' => '45202',
        'country' => 'US',
        'contact_email' => 'giving@riverbend.example',
        'contact_phone' => '(513) 555-0100',
        'receipt_tax_status' => '{legal_name} is a social welfare organization under Section 501(c)(4) of the Internal Revenue Code. EIN {ein}.',
        'receipt_disclosure' => null,
        'signer_name' => 'Jordan Ellis',
        'signer_title' => 'Executive Director',
        'receipt_closing' => 'With thanks.',
    ]);

    $current = app(OrganizationSettingsService::class)->current();

    expect($current->isReadyForReceipts())->toBeTrue()
        ->and($current->formattedEin())->toBe('12-3456789')
        ->and($current->taxStatusStatement())
        ->toBe('Riverbend Community Fund, Inc. is a social welfare organization under Section 501(c)(4) of the Internal Revenue Code. EIN 12-3456789.')
        ->and($current->addressLines())->toBe(['200 Mill Street', 'Riverbend, OH 45202']);
});

it('reads an EIN however it was typed', function (string $typed) {
    $settings = app(UpdateReceiptSettingsAction::class)->handle(new ReceiptSettingsData(legalName: 'Riverbend Community Fund, Inc.', ein: $typed));

    expect($settings->ein)->toBe('123456789');
})->with([
    'with its hyphen' => ['12-3456789'],
    'as nine digits' => ['123456789'],
    'with spaces' => [' 12 3456789 '],
]);

it('goes back to the standard tax status when the wording is left blank', function (?string $typed) {
    OrganizationSetting::factory()->readyForReceipts()->create(['receipt_tax_status' => '{legal_name} is a registered charity, number 1187654.']);

    $settings = app(UpdateReceiptSettingsAction::class)->handle(new ReceiptSettingsData(
        legalName: 'Riverbend Community Fund, Inc.',
        ein: '12-3456789',
        taxStatus: $typed,
    ));

    expect($settings->receipt_tax_status)->toBe(OrganizationSetting::STANDARD_TAX_STATUS)
        ->and($settings->taxStatusStatement())
        ->toBe('Riverbend Community Fund, Inc. is exempt from federal income tax under Section 501(c)(3) of the Internal Revenue Code. EIN 12-3456789.');
})->with([
    'nothing' => [null],
    'only spaces' => ['   '],
]);

it('refuses what a receipt could not carry', function (array $data, string $message) {
    OrganizationSetting::factory()->readyForReceipts()->create();

    expect(fn () => app(UpdateReceiptSettingsAction::class)->handle(new ReceiptSettingsData(...$data)))
        ->toThrow(InvariantViolationException::class, $message);

    $this->assertDatabaseHas('organization_settings', ['ein' => '123456789', 'country' => 'US', 'contact_email' => 'giving@riverbend.example']);
})->with([
    'an EIN that is too short' => [['ein' => '12-345678'], 'An EIN has nine digits, such as 12-3456789.'],
    'an EIN with letters' => [['ein' => '12-34567AB'], 'An EIN has nine digits, such as 12-3456789.'],
    'a country that is not a two-letter code' => [['country' => 'USA'], 'The country must be a two-letter ISO 3166 code.'],
    'a contact email that is not an address' => [['contactEmail' => 'giving at riverbend'], 'The contact email is not a valid email address.'],
    'a tax status with a placeholder nothing fills in' => [
        ['taxStatus' => '{name} is a registered charity. EIN {EIN}.'],
        'The tax status wording can fill in {legal_name} and {ein}. It cannot fill in {name} or {EIN}.',
    ],
]);

it('is no longer ready for receipts once the legal name or the EIN is cleared', function (array $data) {
    OrganizationSetting::factory()->readyForReceipts()->create();

    app(UpdateReceiptSettingsAction::class)->handle(new ReceiptSettingsData(...$data));

    expect(app(OrganizationSettingsService::class)->current()->isReadyForReceipts())->toBeFalse();
})->with([
    'no legal name' => [['ein' => '12-3456789']],
    'no EIN' => [['legalName' => 'Riverbend Community Fund, Inc.']],
]);

it('creates the settings row when the organization has none yet', function () {
    app(UpdateReceiptSettingsAction::class)->handle(new ReceiptSettingsData(legalName: 'Riverbend Community Fund, Inc.', ein: '12-3456789'));

    $this->assertDatabaseCount('organization_settings', 1);
    $this->assertDatabaseHas('organization_settings', [
        'id' => OrganizationSetting::SINGLETON_ID,
        'name' => config('app.name'),
        'legal_name' => 'Riverbend Community Fund, Inc.',
        'receipt_tax_status' => OrganizationSetting::STANDARD_TAX_STATUS,
    ]);
});
