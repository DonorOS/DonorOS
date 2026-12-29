<?php

declare(strict_types=1);

use App\Enums\ImportType;
use App\Services\Imports\ImportFieldCatalog;
use App\Services\Imports\ImportValueParser;
use App\Services\Money\MoneyService;

/**
 * The field suggested for each header that has one.
 *
 * @param  list<string>  $headers
 * @param  array<string, list<string>>  $presets
 * @return array<string, string>
 */
function suggestedFields(ImportType $type, array $headers, array $presets = []): array
{
    $suggested = [];

    foreach ((new ImportFieldCatalog(new ImportValueParser(new MoneyService)))->suggest($type, $headers, $presets) as $index => $field) {
        $suggested[$headers[$index]] = $field;
    }

    return $suggested;
}

it('knows the headers that other systems write', function (ImportType $type, array $fields) {
    expect(suggestedFields($type, array_keys($fields)))->toBe($fields);
})->with([
    'a mailing address' => [ImportType::Constituents, [
        'Mailing Street' => 'address_line1', 'Mailing City' => 'city', 'Mailing State/Province' => 'region',
        'Mailing Zip/Postal Code' => 'postal_code', 'Mailing Country' => 'country', 'Main Phone' => 'phone',
    ]],
    'a state and postal code named both ways' => [ImportType::Constituents, ['State/Region' => 'region', 'Postal/ZIP code' => 'postal_code']],
    'a closed deal' => [ImportType::Gifts, ['Close Date' => 'gift_date', 'Amount' => 'amount']],
    'a contribution' => [ImportType::Gifts, ['Contribution Date' => 'gift_date', 'Campaign Title' => 'campaign', 'Internal Note' => 'memo']],
    'a donation' => [ImportType::Gifts, ['Donated At' => 'gift_date']],
    'a transaction' => [ImportType::Gifts, ['Txn Ref' => 'legacy_gift_id', 'Txn Date' => 'gift_date', 'Cheque No' => 'check_number', 'Donor No' => 'constituent_legacy_id']],
    'a person, in British English' => [ImportType::Constituents, ['Forenames' => 'first_name', 'Surname' => 'last_name', 'Tel' => 'phone', 'Postcode' => 'postal_code', 'Organisation' => 'organization_name']],
    'a campaign' => [ImportType::Campaigns, ['Campaign Title' => 'name']],
]);

it('suggests the column whose header names the field most plainly, wherever it stands', function (ImportType $type, array $headers, array $fields) {
    expect(suggestedFields($type, $headers))->toBe($fields)
        ->and(suggestedFields($type, array_reverse($headers)))->toBe(array_reverse($fields));
})->with([
    'how a gift was paid' => [ImportType::Gifts, ['Gift Type', 'Payment Type'], ['Payment Type' => 'payment_method']],
    'the gift, and the payment behind it' => [ImportType::Gifts, ['Transaction ID', 'Gift ID'], ['Gift ID' => 'legacy_gift_id']],
    'the person, and the account they belong to' => [ImportType::Constituents, ['Account ID', 'Contact ID'], ['Contact ID' => 'legacy_id']],
    'the fund, and its account' => [ImportType::Gifts, ['GL Code', 'Fund'], ['Fund' => 'fund']],
]);

it('suggests the first of two columns whose headers are the same', function () {
    $catalog = new ImportFieldCatalog(new ImportValueParser(new MoneyService));

    expect($catalog->suggest(ImportType::Gifts, ['Amount', 'Date', 'amount']))->toBe([0 => 'amount', 1 => 'gift_date']);
});

it('reads the headers a source names before any of its own', function () {
    expect(suggestedFields(ImportType::Gifts, ['Payment Method', 'How Paid'], ['payment_method' => ['How Paid']]))->toBe(['How Paid' => 'payment_method']);
});
