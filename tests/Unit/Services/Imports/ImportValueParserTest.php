<?php

declare(strict_types=1);

use App\Enums\ImportDateOrder;
use App\Enums\PaymentMethod;
use App\Services\Imports\ImportValueParser;
use App\Services\Money\MoneyService;
use Carbon\CarbonImmutable;

function importParser(): ImportValueParser
{
    return new ImportValueParser(new MoneyService);
}

it('reads an amount as whole cents', function (string $typed, ?int $cents) {
    expect(importParser()->money($typed))->toBe($cents);
})->with([
    ['$1,250.00', 125_000],
    ['1250', 125_000],
    ['$50', 5_000],
    [' $ 1,250.5 ', 125_050],
    ['0.07', 7],
    ['19.99', 1_999],
    ['1,000,000', 100_000_000],
    ['USD 75.00', 7_500],
    ['75.00 USD', 7_500],
    ['-50.00', -5_000],
    ['($50.00)', -5_000],
    ['50.00-', -5_000],
    ['-$50.00', -5_000],
    ['$-50.00', -5_000],
    ['$(50.00)', -5_000],
    ['$50.00-', -5_000],
    ['- $ 50.00', -5_000],
    ["\u{2212}50.00", -5_000],
    ['USD -50.00', -5_000],
    ['-50.00 USD', -5_000],
    ['£50.00', 5_000],
    ['€1,250', 125_000],
    ['-£50.00', -5_000],
    ['(€50.00)', -5_000],
    ['(50.00', null],
    ['50.00)', null],
    ['(-50.00)', null],
    ['--50.00', null],
    ['-50.00-', null],
    ['50-00', null],
    ['$$50', null],
    ['£$50', null],
    ['', null],
    ['fifty', null],
    ['12.345', null],
    ['1,25', null],
    ['1.250,00', null],
    ['$', null],
]);

it('names the currency a code or a sign beside an amount stands for', function (string $typed, string $ours, array $currencies, ?string $other) {
    expect(importParser()->currenciesBeside($typed, $ours))->toBe($currencies)
        ->and(importParser()->otherCurrencyBeside($typed, $ours))->toBe($other);
})->with([
    'no code and no sign' => ['100.00', 'USD', [], null],
    'a dollar sign, which many currencies write' => ['$100.00', 'USD', [], null],
    'a dollar sign, where the books are not in dollars' => ['$100.00', 'GBP', [], null],
    'a code before' => ['EUR 100.00', 'USD', ['EUR'], 'EUR'],
    'a code after, in small letters' => ['100.00 cad', 'USD', ['CAD'], 'CAD'],
    'our own code' => ['USD 100.00', 'USD', ['USD'], null],
    'a sign one currency writes' => ['£100.00', 'USD', ['GBP'], 'GBP'],
    'that sign, where it is ours' => ['£100.00', 'GBP', ['GBP'], null],
    'a sign after a minus' => ['-€100.00', 'USD', ['EUR'], 'EUR'],
    'a sign two currencies write, and neither is ours' => ['¥100', 'USD', ['JPY or CNY'], 'JPY or CNY'],
    'that sign, where one of them is ours' => ['¥100', 'CNY', ['CNY'], null],
    'a code and a sign that disagree' => ['USD £100.00', 'USD', ['USD', 'GBP'], 'GBP'],
]);

it('reads a date in the shapes spreadsheets write them', function (string $typed, ?string $date) {
    expect(importParser()->date($typed, ImportDateOrder::MonthFirst, CarbonImmutable::parse('2026-12-12')))->toBe($date);
})->with([
    ['03/15/2024', '2024-03-15'],
    ['3/5/2024', '2024-03-05'],
    ['3/5/24', '2024-03-05'],
    ['12/31/26', '2026-12-31'],
    ['1/1/27', '1927-01-01'],
    ['6/30/99', '1999-06-30'],
    ['2024-03-15', '2024-03-15'],
    ['2024/3/5', '2024-03-05'],
    ['03-15-2024', '2024-03-15'],
    ['3.15.2024', '2024-03-15'],
    ['20240315', '2024-03-15'],
    ['March 15, 2024', '2024-03-15'],
    ['Mar 15 2024', '2024-03-15'],
    ['Sept. 5, 2024', '2024-09-05'],
    ['15-Mar-2024', '2024-03-15'],
    ['15 March 2024', '2024-03-15'],
    ['5-Jan-24', '2024-01-05'],
    ['2024-03-15 00:00:00', '2024-03-15'],
    ['2024-03-15T14:30:00Z', '2024-03-15'],
    ['2024-03-15 14:30:00 UTC', '2024-03-15'],
    ['3/15/2024 12:00 AM', '2024-03-15'],
    ['3/15/2024 9:05:11 PM', '2024-03-15'],
    ['45366', '2024-03-15'],
    ['2/29/2024', '2024-02-29'],
    ['2/29/2023', null],
    ['13/15/2024', null],
    ['15/03/2024', null],
    ['0/10/2024', null],
    ['3/15/1850', null],
    ['Marchember 5, 2024', null],
    ['yesterday', null],
    ['', null],
    ['12345678901', null],
]);

it('reads the day first when the file writes dates that way', function () {
    expect(importParser()->date('15/03/2024', ImportDateOrder::DayFirst))->toBe('2024-03-15')
        ->and(importParser()->date('03/04/2024', ImportDateOrder::DayFirst))->toBe('2024-04-03')
        ->and(importParser()->date('03/15/2024', ImportDateOrder::DayFirst))->toBeNull()
        ->and(importParser()->date('2024-03-15', ImportDateOrder::DayFirst))->toBe('2024-03-15');
});

it('tells which way round a file writes its dates', function (array $dates, ?ImportDateOrder $order) {
    expect(importParser()->dateOrder($dates))->toBe($order);
})->with([
    'a day that cannot be a month' => [['03/04/2024', '25/12/2024'], ImportDateOrder::DayFirst],
    'a second number that cannot be a month' => [['03/04/2024', '12/25/2024 10:00'], ImportDateOrder::MonthFirst],
    'dates that could be either' => [['03/04/2024', '01/02/2024'], null],
    'dates that disagree' => [['25/12/2024', '12/25/2024'], null],
    'dates in another shape' => [['2024-12-25', 'March 5, 2024', ''], null],
]);

it('reads yes and no', function (string $typed, ?bool $answer) {
    expect(importParser()->boolean($typed))->toBe($answer);
})->with([
    ['Yes', true], ['y', true], ['TRUE', true], ['1', true], ['x', true], ['✓', true],
    ['No', false], ['n', false], ['false', false], ['0', false],
    ['', null], ['maybe', null], ['2', null],
]);

it('reads a payment method', function (string $typed, ?PaymentMethod $method) {
    expect(importParser()->paymentMethod($typed))->toBe($method);
})->with([
    ['Check', PaymentMethod::Check],
    ['CHEQUE', PaymentMethod::Check],
    ['Cash', PaymentMethod::Cash],
    ['Credit Card', PaymentMethod::Card],
    ['Visa', PaymentMethod::Card],
    ['ACH', PaymentMethod::Ach],
    ['E-Check', PaymentMethod::Ach],
    ['Bank transfer', PaymentMethod::Ach],
    ['Donor-Advised Fund', PaymentMethod::Daf],
    ['Stock', PaymentMethod::Stock],
    ['In-Kind', PaymentMethod::InKind],
    ['in_kind', PaymentMethod::InKind],
    ['Gift in kind', PaymentMethod::InKind],
    ["Cashier's Check", PaymentMethod::Check],
    ['Credit/Debit Card', PaymentMethod::Card],
    ['Credit Card Online', PaymentMethod::Card],
    ['Apple Pay', PaymentMethod::Card],
    ['Google Pay', PaymentMethod::Card],
    ['us_bank_account', PaymentMethod::Ach],
    ['DAFpay', PaymentMethod::Daf],
    ['Stripe', PaymentMethod::Other],
    ['Zelle', PaymentMethod::Other],
    // It may be either, so it is not guessed at.
    ['Stock/Property', null],
    ['Other', PaymentMethod::Other],
    ['', null],
    ['Barter', null],
]);

it('reads a country as its two-letter code', function (string $typed, ?string $code) {
    expect(importParser()->country($typed))->toBe($code);
})->with([
    ['US', 'US'], ['us', 'US'], ['USA', 'US'], ['U.S.A.', 'US'], ['United States', 'US'], ['Canada', 'CA'], ['United Kingdom', 'GB'],
    ['Atlantis', null], ['', null],
]);

it('gives a ZIP code back the zeros a spreadsheet dropped', function (string $typed, string $country, string $code) {
    expect(importParser()->postalCode($typed, $country))->toBe($code);
})->with([
    ['2134', 'US', '02134'],
    ['501', 'US', '00501'],
    ['97477', 'US', '97477'],
    ['21341234', 'US', '02134-1234'],
    ['2134-1234', 'US', '02134-1234'],
    ['97477-1234', 'US', '97477-1234'],
    ['K1A 0B1', 'CA', 'K1A 0B1'],
    ['2134', 'AU', '2134'],
]);

it('splits a full name into its parts', function (string $typed, ?string $first, ?string $last) {
    expect(importParser()->name($typed))->toBe(['first' => $first, 'last' => $last]);
})->with([
    ['Ada Lovelace', 'Ada', 'Lovelace'],
    ['Lovelace, Ada', 'Ada', 'Lovelace'],
    ['Mary Jane Watson', 'Mary Jane', 'Watson'],
    ['Lovelace,', null, 'Lovelace'],
    ['Cher', null, 'Cher'],
    ['', null, null],
]);
