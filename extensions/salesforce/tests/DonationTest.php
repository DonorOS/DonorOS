<?php

declare(strict_types=1);

use App\Enums\ImportType;
use App\Services\Imports\ImportSourceManager;
use DonorOS\Salesforce\Mapping\Shares;
use DonorOS\Salesforce\SalesforceSource;
use DonorOS\Salesforce\Testing\FakeSalesforce;
use DonorOS\Salesforce\Testing\SalesforceRecords;

/*
 * What one opportunity becomes: which of its money was received, who gave
 * it, which funds it went to, whom it recognizes, and what is left out.
 * The parts of a gift always add up to the money received.
 */

/**
 * The rows and the counts of one opportunity, which is of the Vale
 * household and Marian Vale's unless it says otherwise. IDs are shown as
 * their object's three characters and their place.
 *
 * @param  array<string, mixed>  $values  The opportunity's own values.
 * @param  array<string, list<array<string, mixed>>>  $details  What belongs to it, by object.
 * @return array{list<array<string, string>>, array<string, int>}
 */
function salesforceDonation(array $values, array $details = []): array
{
    $salesforce = FakeSalesforce::install()
        ->with('Account', [
            ['Id' => SalesforceRecords::id('001', 1), 'Name' => 'Vale Household', 'npe01__SYSTEMIsIndividual__c' => true, 'npe01__SYSTEM_AccountType__c' => 'Household Account'],
            ['Id' => SalesforceRecords::id('001', 3), 'Name' => 'Larkfield Community Foundation'],
            ['Id' => SalesforceRecords::id('001', 5), 'Name' => 'Brightwater Hardware'],
        ])
        ->with('Opportunity', [[
            'Id' => SalesforceRecords::id('006', 1), 'AccountId' => SalesforceRecords::id('001', 1), 'npsp__Primary_Contact__c' => SalesforceRecords::id('003', 1),
            'Amount' => FakeSalesforce::number('100.0'), 'CloseDate' => '2025-04-12', 'IsWon' => true, ...$values,
        ]]);

    foreach ($details as $object => $records) {
        $salesforce->with($object, $records);
    }

    $page = app(ImportSourceManager::class)->find(SalesforceSource::KEY)?->page(ImportType::Gifts, null);

    return [
        array_map(fn (array $row): array => array_filter(array_map(SalesforceRecords::short(...), $row), fn (string $value): bool => $value !== ''), $page->rows ?? []),
        $page->leftOut ?? [],
    ];
}

/**
 * One column of each row.
 *
 * @param  list<array<string, string>>  $rows
 * @return list<string>
 */
function salesforceColumn(array $rows, string $field): array
{
    return array_map(fn (array $row): string => $row[$field] ?? '', $rows);
}

/**
 * @return array<string, mixed>
 */
function salesforcePartialCredit(int $place, int $contact, string $amount, string $role = ''): array
{
    return ['Id' => SalesforceRecords::id('a0P', $place), 'npsp__Opportunity__c' => SalesforceRecords::id('006', 1), 'npsp__Contact__c' => SalesforceRecords::id('003', $contact), 'npsp__Amount__c' => FakeSalesforce::number($amount), 'npsp__Role_Name__c' => $role];
}

/**
 * @return array<string, mixed>
 */
function salesforceAccountCredit(int $place, int $account, string $amount): array
{
    return ['Id' => SalesforceRecords::id('a0S', $place), 'npsp__Opportunity__c' => SalesforceRecords::id('006', 1), 'npsp__Account__c' => SalesforceRecords::id('001', $account), 'npsp__Amount__c' => FakeSalesforce::number($amount)];
}

describe('which money is a gift', function () {
    it('takes a won donation with no payments on the day it closed', function () {
        expect(salesforceDonation(['Description' => 'With thanks']))->toBe([[[
            'legacy_gift_id' => '006-1', 'constituent_legacy_id' => '003-1', 'gift_date' => '2025-04-12', 'payment_method' => 'other', 'amount' => '100.00', 'memo' => 'With thanks',
        ]], []]);
    });

    it('takes each payment under its own ID, whatever part of the donation it is', function (array $payments, array $ids, array $amounts) {
        [$rows] = salesforceDonation([], ['npe01__OppPayment__c' => array_map(fn (array $payment): array => SalesforceRecords::payment(...$payment), $payments)]);

        expect(salesforceColumn($rows, 'legacy_gift_id'))->toBe($ids)->and(salesforceColumn($rows, 'amount'))->toBe($amounts);
    })->with([
        'the whole' => [[[1, 1, '100.0', '2025-04-10']], ['a01-1'], ['100.00']],
        'a part' => [[[1, 1, '40.0', '2025-04-10']], ['a01-1'], ['40.00']],
        'two parts, in the order they were paid' => [[[1, 1, '60.0', '2025-05-10'], [2, 1, '40.0', '2025-04-10']], ['a01-2', 'a01-1'], ['40.00', '60.00']],
        'more than the whole' => [[[1, 1, '120.0', '2025-04-10']], ['a01-1'], ['120.00']],
    ]);

    it('takes a paid payment of a donation not yet won', function () {
        [$rows, $leftOut] = salesforceDonation(['IsWon' => false], ['npe01__OppPayment__c' => [
            SalesforceRecords::payment(1, 1, '25.0', '2025-01-10'),
            SalesforceRecords::payment(2, 1, '75.0', null, ['npe01__Paid__c' => false]),
        ]]);

        expect(salesforceColumn($rows, 'amount'))->toBe(['25.00'])->and($leftOut)->toBe(['payments not paid, or written off' => 1]);
    });

    it('leaves out what was not received, and counts it', function (array $values, array $payments, string $what) {
        expect(salesforceDonation($values, ['npe01__OppPayment__c' => array_map(fn (array $payment): array => SalesforceRecords::payment(...$payment), $payments)]))->toBe([[], [$what => 1]]);
    })->with([
        'a prospect' => [['IsWon' => false], [], 'pledges, prospects, and lost donations with nothing paid'],
        'a pledge' => [['IsWon' => false], [[1, 1, '100.0', null, ['npe01__Paid__c' => false]]], 'pledges, prospects, and lost donations with nothing paid'],
        'a won donation never marked as paid' => [[], [[1, 1, '100.0', null, ['npe01__Paid__c' => false]]], 'won donations with no payment marked as paid'],
        'a payment marked as paid and written off' => [[], [[1, 1, '100.0', '2025-04-12', ['npe01__Written_Off__c' => true]]], 'won donations with no payment marked as paid'],
        'no amount' => [['Amount' => null], [], 'donations and payments with no amount'],
        'an amount of nothing' => [fn (): array => ['Amount' => FakeSalesforce::number('0.0')], [], 'donations and payments with no amount'],
    ]);

    it('dates a payment by its own day, and one with none by the day the donation closed only when it is the whole', function () {
        [$whole] = salesforceDonation([], ['npe01__OppPayment__c' => [SalesforceRecords::payment(1, 1, '100.0', null)]]);

        expect(salesforceColumn($whole, 'gift_date'))->toBe(['2025-04-12']);
    });

    it('gives a part with no date none, so that the check sets it aside', function () {
        [$part] = salesforceDonation([], ['npe01__OppPayment__c' => [SalesforceRecords::payment(1, 1, '40.0', null)]]);

        expect(salesforceColumn($part, 'gift_date'))->toBe(['']);
    });

    it('hands over an amount that is no sum of money as it is, for the check to set aside', function () {
        [$rows] = salesforceDonation(['Amount' => FakeSalesforce::number('100.005')]);

        expect(salesforceColumn($rows, 'amount'))->toBe(['100.005']);
    });

    it('reads each payment method for what it is, and any other as other', function (string $method, string $kind) {
        [$rows] = salesforceDonation([], ['npe01__OppPayment__c' => [SalesforceRecords::payment(1, 1, '100.0', '2025-04-12', ['npe01__Payment_Method__c' => $method, 'npe01__Check_Reference_Number__c' => '1042'])]]);

        expect($rows[0]['payment_method'])->toBe($kind)
            ->and($rows[0]['check_number'] ?? null)->toBe($kind === 'check' ? '1042' : null);
    })->with([
        ['Check', 'check'], ['Cash', 'cash'], ['Credit Card', 'card'], ['ACH/eCheck', 'ach'], ['EFT', 'ach'], ['Donor-Advised Fund', 'daf'],
        ['Stock', 'stock'], ['In-Kind', 'in_kind'], ['PayPal', 'other'], ['Gift Card', 'other'],
    ]);

    it('says what was given in kind or in stock', function (array $values, ?string $method, string $description) {
        [$rows] = salesforceDonation($values, ['npe01__OppPayment__c' => $method === null ? [] : [SalesforceRecords::payment(1, 1, '100.0', '2025-04-12', ['npe01__Payment_Method__c' => $method])]]);

        expect($rows[0]['asset_description'])->toBe($description)
            // What an in-kind gift was worth is not what its donor received.
            ->and($rows[0])->not->toHaveKey('fair_market_value');
    })->with([
        'its description, as text' => [fn (): array => ['npsp__In_Kind_Type__c' => 'Goods', 'npsp__In_Kind_Description__c' => '<p>Bread &amp; rolls</p><p>Two crates</p>', 'npsp__Fair_Market_Value__c' => FakeSalesforce::number('100.0')], null, "Bread & rolls\nTwo crates"],
        'only its type' => [['npsp__In_Kind_Type__c' => 'Services'], null, 'Services'],
        'nothing but the method' => [[], 'In-Kind', 'Given in kind'],
        'stock, by the donation\'s own description' => [['Description' => '40 shares'], 'Stock', '40 shares'],
        'stock, with nothing said of it' => [[], 'Stock', 'Stock'],
    ]);

    it('leaves out a check number that is longer than DonorOS keeps, and not the gift', function () {
        [$rows, $leftOut] = salesforceDonation([], ['npe01__OppPayment__c' => [SalesforceRecords::payment(1, 1, '100.0', '2025-04-12', ['npe01__Payment_Method__c' => 'Check', 'npe01__Check_Reference_Number__c' => str_repeat('9', 33)])]]);

        expect($rows)->toHaveCount(1)->and($rows[0])->not->toHaveKey('check_number')
            ->and($leftOut)->toBe(['check numbers longer than DonorOS keeps' => 1]);
    });

    it('takes a gift for acknowledged only when Salesforce says it was', function (array $values, array $payment, bool $isAcknowledged) {
        [$rows] = salesforceDonation($values, ['npe01__OppPayment__c' => [SalesforceRecords::payment(1, 1, '100.0', '2025-04-12', $payment)]]);

        expect(($rows[0]['acknowledged'] ?? '') === 'yes')->toBe($isAcknowledged);
    })->with([
        'acknowledged' => [['npsp__Acknowledgment_Status__c' => 'Acknowledged'], [], true],
        'a date' => [['npsp__Acknowledgment_Date__c' => '2025-04-15'], [], true],
        'its payment acknowledged' => [[], ['npsp__Payment_Acknowledgment_Status__c' => 'Acknowledged'], true],
        'still to be' => [['npsp__Acknowledgment_Status__c' => 'To Be Acknowledged'], [], false],
        'not to be' => [['npsp__Acknowledgment_Status__c' => 'Do Not Acknowledge'], [], false],
        'nothing said' => [[], [], false],
    ]);

    it('takes a donation\'s acknowledgement for none of its several payments', function () {
        [$rows] = salesforceDonation(['npsp__Acknowledgment_Status__c' => 'Acknowledged'], ['npe01__OppPayment__c' => [
            SalesforceRecords::payment(1, 1, '50.0', '2025-04-12', ['npsp__Payment_Acknowledged_Date__c' => '2025-04-14']),
            SalesforceRecords::payment(2, 1, '50.0', '2025-05-12'),
        ]]);

        expect(salesforceColumn($rows, 'acknowledged'))->toBe(['yes', '']);
    });
});

describe('who gave it', function () {
    it('credits a person\'s donation to its primary contact, and an organization\'s to the organization', function () {
        [$rows] = salesforceDonation(['AccountId' => SalesforceRecords::id('001', 3)]);

        expect($rows[0]['constituent_legacy_id'])->toBe('001-3')
            ->and($rows[0]['soft_credit_legacy_id'])->toBe('003-1');
    });

    it('finds the contact by role when the donation names none', function () {
        [$rows] = salesforceDonation(['npsp__Primary_Contact__c' => null], ['OpportunityContactRole' => [SalesforceRecords::role(1, 1, 7, 'Household Member'), SalesforceRecords::role(2, 1, 2, 'Donor', isPrimary: true)]]);

        expect($rows[0]['constituent_legacy_id'])->toBe('003-2');
    });

    it('names the household when it holds no contact, so that the check sets the gift aside', function () {
        [$rows] = salesforceDonation(['npsp__Primary_Contact__c' => null]);

        expect($rows[0]['constituent_legacy_id'])->toBe('001-1');
    });
});

describe('which funds it went to', function () {
    it('shares a gift among its allocations, and keeps the rest under no fund', function (array $allocations, array $funds) {
        [$rows, $leftOut] = salesforceDonation(['Amount' => FakeSalesforce::number('100.01')], ['npsp__Allocation__c' => array_map(
            fn (int $index, array $allocation): array => SalesforceRecords::allocation($index + 1, 1, $allocation[0], [$allocation[1] => FakeSalesforce::number($allocation[2])]),
            array_keys($allocations),
            $allocations,
        )]);

        expect(array_combine(salesforceColumn($rows, 'fund_legacy_id'), salesforceColumn($rows, 'amount')))->toBe($funds)
            ->and($leftOut)->toBe([]);
    })->with([
        'none' => [[], ['' => '100.01']],
        'amounts for all of it' => [[[1, 'npsp__Amount__c', '60.01'], [2, 'npsp__Amount__c', '40.0']], ['a0G-1' => '60.01', 'a0G-2' => '40.00']],
        'an amount for part of it' => [[[1, 'npsp__Amount__c', '60.0']], ['a0G-1' => '60.00', '' => '40.01']],
        'halves, with a cent left over' => [[[1, 'npsp__Percent__c', '50.0'], [2, 'npsp__Percent__c', '50.0']], ['a0G-1' => '50.01', 'a0G-2' => '50.00']],
        'thirds, as finely as NPSP keeps them' => [[[1, 'npsp__Percent__c', '33.333333'], [2, 'npsp__Percent__c', '33.333333'], [3, 'npsp__Percent__c', '33.333334']], ['a0G-1' => '33.34', 'a0G-2' => '33.33', 'a0G-3' => '33.34']],
        'an amount and a percentage' => [[[1, 'npsp__Amount__c', '20.0'], [2, 'npsp__Percent__c', '10.0']], ['a0G-1' => '20.00', 'a0G-2' => '10.00', '' => '70.01']],
        'one fund twice' => [[[1, 'npsp__Amount__c', '20.0'], [1, 'npsp__Amount__c', '30.0']], ['a0G-1' => '50.00', '' => '50.01']],
    ]);

    it('puts the whole gift under no fund when its allocations come to more than it', function (string $column, string $value) {
        [$rows, $leftOut] = salesforceDonation([], ['npsp__Allocation__c' => [SalesforceRecords::allocation(1, 1, 1, [$column => FakeSalesforce::number($value)]), SalesforceRecords::allocation(2, 1, 2, ['npsp__Amount__c' => FakeSalesforce::number('30.0')])]]);

        expect($rows)->toHaveCount(1)
            ->and($rows[0])->not->toHaveKey('fund_legacy_id')
            ->and($rows[0]['amount'])->toBe('100.00')
            ->and($leftOut)->toBe(['donations and payments with allocations that do not fit their amount' => 1]);
    })->with([
        'by amount' => ['npsp__Amount__c', '70.01'],
        'by percentage' => ['npsp__Percent__c', '70.01'],
        'by a percentage that is none' => ['npsp__Percent__c', '101.0'],
        'by less than nothing' => ['npsp__Amount__c', '-5.0'],
    ]);

    it('takes a payment\'s own allocations before the donation\'s', function () {
        [$rows] = salesforceDonation([], [
            'npe01__OppPayment__c' => [SalesforceRecords::payment(1, 1, '50.0', '2025-04-12'), SalesforceRecords::payment(2, 1, '50.0', '2025-05-12')],
            'npsp__Allocation__c' => [
                SalesforceRecords::allocation(1, 1, 1, ['npsp__Amount__c' => FakeSalesforce::number('50.0')]),
                [...SalesforceRecords::allocation(2, 1, 2, ['npsp__Amount__c' => FakeSalesforce::number('50.0')]), 'npsp__Opportunity__c' => null, 'npsp__Payment__c' => SalesforceRecords::id('a01', 1)],
            ],
        ]);

        expect(array_map(null, salesforceColumn($rows, 'legacy_gift_id'), salesforceColumn($rows, 'fund_legacy_id'), salesforceColumn($rows, 'amount')))->toBe([
            ['a01-1', 'a0G-2', '50.00'],
            // The donation's own allocation is shared over what was paid with none of its own.
            ['a01-2', 'a0G-1', '25.00'],
            ['a01-2', '', '25.00'],
        ]);
    });

    it('shares each fund\'s part over the payments, to the cent and to no more than it is', function () {
        [$rows] = salesforceDonation(['Amount' => FakeSalesforce::number('100.0')], [
            'npe01__OppPayment__c' => array_map(fn (int $place): array => SalesforceRecords::payment($place, 1, $place === 7 ? '14.26' : '14.29', "2025-0{$place}-01"), range(1, 7)),
            'npsp__Allocation__c' => [
                SalesforceRecords::allocation(1, 1, 1, ['npsp__Amount__c' => FakeSalesforce::number('33.33')]),
                SalesforceRecords::allocation(2, 1, 2, ['npsp__Amount__c' => FakeSalesforce::number('0.05')]),
            ],
        ]);
        $cents = fn (string $amount): int => (int) str_replace('.', '', $amount);
        $by = fn (string $field): array => array_map(
            fn (array $group): int => array_sum(array_map(fn (array $row): int => $cents($row['amount']), $group)),
            collect($rows)->groupBy(fn (array $row): string => $row[$field] ?? '')->toArray(),
        );

        expect($by('fund_legacy_id'))->toEqualCanonicalizing(['a0G-1' => 3_333, '' => 6_662, 'a0G-2' => 5])
            ->and(array_values($by('legacy_gift_id')))->toBe([1_429, 1_429, 1_429, 1_429, 1_429, 1_429, 1_426]);
    });

    it('puts what was paid beyond the donation under no fund', function () {
        [$rows] = salesforceDonation([], [
            'npe01__OppPayment__c' => [SalesforceRecords::payment(1, 1, '120.0', '2025-04-12')],
            'npsp__Allocation__c' => [SalesforceRecords::allocation(1, 1, 1, ['npsp__Percent__c' => FakeSalesforce::number('100.0')])],
        ]);

        expect(array_combine(salesforceColumn($rows, 'fund_legacy_id'), salesforceColumn($rows, 'amount')))->toBe(['a0G-1' => '100.00', '' => '20.00']);
    });

    it('gives the cents left over to the largest remainders, and of two the same to the first', function (int $amount, array $weights, array $shares) {
        expect(Shares::of($amount, $weights))->toBe($shares)
            ->and(array_sum($shares))->toBe(array_sum($weights) === 0 ? 0 : $amount);
    })->with([
        [100, [1, 1, 1], [34, 33, 33]],
        [100, [1, 2, 1], [25, 50, 25]],
        [101, [50, 25, 25], [51, 25, 25]],
        [2, [1, 1, 1], [1, 1, 0]],
        [0, [5, 5], [0, 0]],
        [5, [0, 0], [0, 0]],
        // More than an integer holds when the two are multiplied.
        [9_000_000_000_000_00, [6_000_000_000_000_00, 3_000_000_000_000_00], [6_000_000_000_000_00, 3_000_000_000_000_00]],
    ]);

    it('never gives a share more than its weight while the amount is no more than all of them', function () {
        foreach ([[7, 11, 13], [1, 1, 98], [3, 0, 5, 1]] as $weights) {
            foreach (range(0, array_sum($weights)) as $amount) {
                $shares = Shares::of($amount, $weights);

                expect(array_sum($shares))->toBe($amount);

                foreach ($shares as $index => $share) {
                    expect($share)->toBeLessThanOrEqual($weights[$index]);
                }
            }
        }
    });
});

describe('whom it recognizes', function () {
    it('takes the first soft credit Salesforce records, and counts the others', function (int $account, array $details, array $credit, array $leftOut) {
        [$rows, $counted] = salesforceDonation(['AccountId' => SalesforceRecords::id('001', $account)], $details);

        expect(array_map(fn (string $field): string => $rows[0][$field] ?? '', ['soft_credit_legacy_id', 'soft_credit_amount', 'soft_credit_type']))->toBe($credit)
            ->and($counted)->toBe($leftOut);
    })->with([
        'none' => [1, [], ['', '', ''], []],
        'a contact role, for the whole' => [1, fn (): array => ['OpportunityContactRole' => [SalesforceRecords::role(1, 1, 2, 'Soft Credit')]], ['003-2', '', ''], []],
        'a matched donor' => [1, fn (): array => ['OpportunityContactRole' => [SalesforceRecords::role(1, 1, 2, 'Matched Donor')]], ['003-2', '', 'employer_match'], []],
        'a role that gives none' => [1, fn (): array => ['OpportunityContactRole' => [SalesforceRecords::role(1, 1, 2, 'Household Member')]], ['', '', ''], ['contact roles that give no soft credit' => 1]],
        'an organization\'s primary contact, whose own role says nothing more' => [3, fn (): array => ['OpportunityContactRole' => [SalesforceRecords::role(1, 1, 1, 'Soft Credit', isPrimary: true)]], ['003-1', '', ''], []],
        'part of it, for a contact with a role as well' => [
            1,
            fn (): array => [
                'OpportunityContactRole' => [SalesforceRecords::role(1, 1, 2, 'Solicitor')],
                'npsp__Partial_Soft_Credit__c' => [salesforcePartialCredit(1, 2, '30.0', 'Solicitor')],
            ],
            ['003-2', '30.00', 'solicitor'],
            [],
        ],
        'two parts for one contact' => [1, fn (): array => ['npsp__Partial_Soft_Credit__c' => [salesforcePartialCredit(1, 2, '30.0'), salesforcePartialCredit(2, 2, '20.0')]], ['003-2', '50.00', ''], []],
        'an organization, after a contact' => [
            1,
            fn (): array => [
                'OpportunityContactRole' => [SalesforceRecords::role(1, 1, 2, 'Soft Credit')],
                'npsp__Account_Soft_Credit__c' => [salesforceAccountCredit(1, 3, '100.0')],
            ],
            ['003-2', '', ''],
            ['soft credits beyond the first on a donation' => 1],
        ],
        'an organization' => [1, fn (): array => ['npsp__Account_Soft_Credit__c' => [salesforceAccountCredit(1, 5, '60.0')]], ['001-5', '60.00', ''], []],
        'a household' => [3, fn (): array => ['npsp__Account_Soft_Credit__c' => [salesforceAccountCredit(1, 1, '60.0')]], ['003-1', '', ''], ['soft credits to a household and not a person' => 1]],
        'its own donor' => [1, fn (): array => ['npsp__Partial_Soft_Credit__c' => [salesforcePartialCredit(1, 1, '100.0')]], ['', '', ''], ['soft credits to the donor of the donation' => 1]],
        'more than it' => [1, fn (): array => ['npsp__Partial_Soft_Credit__c' => [salesforcePartialCredit(1, 2, '100.01')]], ['', '', ''], ['soft credits for more than the donation' => 1]],
        'no amount' => [1, fn (): array => ['npsp__Partial_Soft_Credit__c' => [salesforcePartialCredit(1, 2, '0.0')]], ['', '', ''], ['soft credits with no amount or no one to credit' => 1]],
    ]);

    it('gives a soft credit for the roles the organization names', function () {
        config(['donoros-salesforce.soft_credit_roles' => ' Influencer , household member']);
        [$rows, $leftOut] = salesforceDonation([], ['OpportunityContactRole' => [SalesforceRecords::role(1, 1, 2, 'Household Member'), SalesforceRecords::role(2, 1, 4, 'Soft Credit')]]);

        expect([$rows[0]['soft_credit_legacy_id'], $rows[0]['soft_credit_type']])->toBe(['003-2', 'household_member'])
            ->and($leftOut)->toBe(['contact roles that give no soft credit' => 1]);
    });

    it('shares a partial credit over the payments and their funds, to the cent and never past a row', function () {
        [$rows] = salesforceDonation(['Amount' => FakeSalesforce::number('100.0')], [
            'npe01__OppPayment__c' => array_map(fn (int $place): array => SalesforceRecords::payment($place, 1, $place === 3 ? '33.34' : '33.33', "2025-0{$place}-01"), range(1, 3)),
            'npsp__Allocation__c' => [SalesforceRecords::allocation(1, 1, 1, ['npsp__Amount__c' => FakeSalesforce::number('70.0')])],
            'npsp__Partial_Soft_Credit__c' => [salesforcePartialCredit(1, 2, '50.01')],
        ]);
        $cents = fn (string $field): array => array_map(fn (string $amount): int => (int) str_replace('.', '', $amount), salesforceColumn($rows, $field));

        expect($rows)->toHaveCount(6)
            ->and(array_sum($cents('amount')))->toBe(10_000)
            ->and(array_sum($cents('soft_credit_amount')))->toBe(5_001)
            ->and(array_filter(array_map(fn (int $amount, int $credit): bool => $credit > $amount, $cents('amount'), $cents('soft_credit_amount'))))->toBe([]);
    });
});

describe('money that went back', function () {
    it('follows its gift as a refund of the gift its payment became', function (array $payments, string $refundOf, string $amount) {
        [$rows] = salesforceDonation([], ['npe01__OppPayment__c' => array_map(function (array $payment): array {
            $original = $payment[4]['original'] ?? null;
            unset($payment[4]['original']);

            return [...SalesforceRecords::payment(...$payment), 'npsp__OriginalPayment__c' => $original === null ? null : SalesforceRecords::id('a01', $original)];
        }, $payments)]);
        $refund = $rows[count($rows) - 1];

        expect($refund['legacy_gift_id'])->toBe('a01-9')
            ->and($refund['amount'])->toBe($amount)
            ->and($refund['constituent_legacy_id'])->toBe('003-1')
            ->and($refund['refund_of_legacy_gift_id'] ?? '')->toBe($refundOf);
    })->with([
        'of the whole' => [[[1, 1, '100.0', '2025-04-12'], [9, 1, '-100.0', '2025-05-01', ['original' => 1]]], 'a01-1', '-100.00'],
        'of one of several' => [[[1, 1, '50.0', '2025-04-12'], [2, 1, '50.0', '2025-04-13'], [9, 1, '-20.0', '2025-05-01', ['original' => 2]]], 'a01-2', '-20.00'],
        'written as more than nothing' => [[[1, 1, '100.0', '2025-04-12'], [9, 1, '30.0', '2025-05-01', ['original' => 1, 'npsp__DebitType__c' => 'Partial Refund']]], 'a01-1', '-30.00'],
        'of a payment of another donation' => [[[1, 1, '100.0', '2025-04-12'], [9, 1, '-30.0', '2025-05-01', ['original' => 8]]], 'a01-8', '-30.00'],
        // The check sets this one aside: which gift it refunds is never guessed at.
        'of a payment it does not name' => [[[1, 1, '100.0', '2025-04-12'], [9, 1, '-30.0', '2025-05-01']], '', '-30.00'],
    ]);

    it('leaves the gift itself as it was received', function () {
        [$rows, $leftOut] = salesforceDonation([], ['npe01__OppPayment__c' => [
            SalesforceRecords::payment(1, 1, '100.0', '2025-04-12'),
            SalesforceRecords::payment(2, 1, '-100.0', '2025-05-01', ['npsp__OriginalPayment__c' => SalesforceRecords::id('a01', 1), 'npsp__DebitType__c' => 'Refund']),
        ]]);

        expect(salesforceColumn($rows, 'amount'))->toBe(['100.00', '-100.00'])->and($leftOut)->toBe([]);
    });

    it('leaves out a refund of nothing, and counts it', function () {
        [$rows, $leftOut] = salesforceDonation([], ['npe01__OppPayment__c' => [
            SalesforceRecords::payment(1, 1, '100.0', '2025-04-12'),
            SalesforceRecords::payment(2, 1, '0.0', '2025-05-01', ['npsp__DebitType__c' => 'Refund']),
        ]]);

        expect($rows)->toHaveCount(1)->and($leftOut)->toBe(['donations and payments with no amount' => 1]);
    });
});
