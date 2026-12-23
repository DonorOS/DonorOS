<?php

declare(strict_types=1);

use App\Contracts\Imports\Data\SourcePage;
use App\Contracts\Payments\Data\ConnectionCheck;
use App\Enums\ImportType;
use App\Exceptions\ImportSourceChangedException;
use App\Exceptions\ImportSourceUnavailableException;
use App\Services\Imports\ImportFieldCatalog;
use App\Services\Imports\ImportSourceManager;
use DonorOS\NeonCrm\Api\NeonCrmApi;
use DonorOS\NeonCrm\NeonCrmSource;
use DonorOS\NeonCrm\Testing\FakeNeonCrm;
use DonorOS\NeonCrm\Testing\NeonCrmRecords;
use Illuminate\Http\Client\StrayRequestException;
use Illuminate\Support\Facades\Cache;

/*
 * Neon CRM as a source: what each kind of record becomes, how each is read
 * a page at a time, and what happens when Neon CRM cannot be read, or its
 * records change while they are read. Neon CRM is never reached:
 * FakeNeonCrm answers as its published reference says it does.
 */

function neonCrm(): NeonCrmSource
{
    $source = app(ImportSourceManager::class)->find(NeonCrmSource::KEY);

    expect($source)->toBeInstanceOf(NeonCrmSource::class);

    return $source;
}

/**
 * Every page of a kind, read to the end. Each cursor goes through JSON, as
 * the run that keeps it does.
 *
 * @return list<SourcePage>
 */
function neonCrmPages(ImportType $type): array
{
    $pages = [];
    $cursor = null;

    do {
        $page = neonCrm()->page($type, $cursor);
        $pages[] = $page;
        $cursor = $page->next === null ? null : json_decode((string) json_encode($page->next), true);
    } while ($cursor !== null && count($pages) < 500);

    return $pages;
}

/**
 * The rows of every page of a kind, each with only the values it has.
 *
 * @return list<array<string, string>>
 */
function neonCrmRows(ImportType $type): array
{
    return array_values(array_map(
        fn (array $row): array => array_filter($row, fn (string $value): bool => $value !== ''),
        array_merge(...array_map(fn (SourcePage $page): array => $page->rows, neonCrmPages($type))),
    ));
}

/**
 * What every page of a kind left out, added up.
 *
 * @return array<string, int>
 */
function neonCrmLeftOut(ImportType $type): array
{
    $counts = [];

    foreach (neonCrmPages($type) as $page) {
        foreach ($page->leftOut as $what => $count) {
            $counts[$what] = ($counts[$what] ?? 0) + $count;
        }
    }

    ksort($counts);

    return $counts;
}

/**
 * Hold only one donation, and give the rows it becomes.
 *
 * @param  list<array<string, mixed>>  $payments
 * @param  array<string, mixed>  $more
 * @return list<array<string, string>>
 */
function rowsOfDonation(FakeNeonCrm $neon, string $amount, array $payments, array $more = []): array
{
    $neon->replace('pledges', [])->replace('donations', [NeonCrmRecords::donation('4001', '1002', '2025-03-04', $amount, $payments, $more)]);

    return neonCrmRows(ImportType::Gifts);
}

beforeEach(function () {
    $this->neon = NeonCrmRecords::install();
});

describe('what each kind becomes', function () {
    it('reads funds with their codes', function () {
        expect(neonCrmRows(ImportType::Funds))->toBe([
            ['legacy_id' => '11', 'name' => 'Food Pantry', 'code' => 'PANTRY', 'active' => 'yes'],
            ['legacy_id' => '12', 'name' => 'Building Renovation', 'code' => 'BLDG', 'active' => 'yes'],
            ['legacy_id' => '13', 'name' => 'Holiday Meals 2019', 'active' => 'no'],
        ]);
    });

    it('leaves out a code longer than DonorOS keeps, and keeps the fund', function () {
        $this->neon->replace('funds', [['id' => '14', 'code' => str_repeat('A', 33), 'name' => 'Scholarships', 'status' => 'ACTIVE']]);

        expect(neonCrmRows(ImportType::Funds))->toBe([['legacy_id' => '14', 'name' => 'Scholarships', 'active' => 'yes']])
            ->and(neonCrmLeftOut(ImportType::Funds))->toBe(['fund and campaign codes longer than DonorOS keeps' => 1]);
    });

    it('reads a campaign after the one it is part of, and takes a goal of nothing for no goal', function () {
        expect(neonCrmRows(ImportType::Campaigns))->toBe([
            ['legacy_id' => '22', 'name' => 'Annual Giving', 'code' => 'ANNUAL', 'active' => 'yes'],
            ['legacy_id' => '21', 'name' => 'Spring Appeal 2025', 'code' => 'SPR25', 'parent_legacy_id' => '22', 'starts_on' => '2025-04-01', 'ends_on' => '2025-06-30', 'goal' => '50000', 'active' => 'yes'],
            ['legacy_id' => '23', 'name' => 'Year-End 2024', 'starts_on' => '2024-11-01', 'ends_on' => '2024-12-31', 'active' => 'no'],
        ]);
    });

    it('keeps a campaign whose parent is gone, or leads back to it, and counts the link', function () {
        $campaign = fn (string $id, string $parent): array => ['id' => $id, 'name' => "Campaign {$id}", 'parentCampaign' => ['id' => $parent], 'status' => 'ACTIVE'];
        $this->neon->replace('campaigns', [$campaign('31', '99'), $campaign('32', '33'), $campaign('33', '32')]);

        expect(array_map(fn (array $row): array => [$row['legacy_id'], $row['parent_legacy_id'] ?? null], neonCrmRows(ImportType::Campaigns)))->toBe([['31', null], ['33', null], ['32', '33']])
            ->and(neonCrmLeftOut(ImportType::Campaigns))->toBe(['links to a parent campaign that Neon CRM no longer has' => 2]);
    });

    it('reads accounts in order of their IDs, with their households, contact details, and preferences', function () {
        expect(neonCrmRows(ImportType::Constituents))->toBe([
            ['legacy_id' => '998', 'type' => 'individual', 'first_name' => 'June', 'last_name' => 'Okafor', 'deceased' => 'yes', 'do_not_mail' => 'yes'],
            // Linked to a company, and still a person.
            [
                'legacy_id' => '1001', 'type' => 'individual', 'prefix' => 'Mr.', 'first_name' => 'Marcus', 'middle_name' => 'David', 'last_name' => 'Vale', 'suffix' => 'Jr.', 'household_key' => '501',
                'email' => 'marcus.vale@example.org', 'other_emails' => 'mvale@work.example',
                // One number written two ways is one, and a fax number is not a phone to call.
                'phone' => '(555) 555-0141', 'other_phones' => '555.555.0142; 555-555-0143',
                'address_line1' => '219 Oak Hill Drive', 'address_line2' => 'Unit 2', 'city' => 'Springfield', 'region' => 'OR', 'postal_code' => '97478-1204', 'country' => 'US',
                'do_not_call' => 'yes',
            ],
            // Leaving email campaigns does not refuse all email.
            [
                'legacy_id' => '1002', 'type' => 'individual', 'prefix' => 'Ms.', 'first_name' => 'Elena', 'last_name' => 'Vale', 'household_key' => '501', 'email' => 'elena.vale@example.org',
                'address_line1' => '219 Oak Hill Drive', 'address_line2' => 'Unit 2', 'city' => 'Springfield', 'region' => 'OR', 'postal_code' => '97478', 'country' => 'US',
            ],
            [
                'legacy_id' => '1003', 'type' => 'organization', 'organization_name' => 'Larkspur Community Foundation', 'email' => 'grants@larkspur.example', 'phone' => '(555) 555-0150',
                'address_line1' => '12 Market Street', 'city' => 'Salem', 'region' => 'OR', 'postal_code' => '97301', 'country' => 'US',
            ],
            [
                'legacy_id' => '1005', 'type' => 'individual', 'first_name' => 'Priya', 'last_name' => 'Anand', 'email' => 'priya.anand@example.org',
                'address_line1' => '77 Rue des Tilleuls', 'city' => 'Bruges', 'region' => 'Flanders', 'postal_code' => '8000', 'country' => 'BE', 'do_not_email' => 'yes',
            ],
        ])
            ->and(neonCrmLeftOut(ImportType::Constituents))->toBe([
                'choices to leave email campaigns, which do not refuse all email' => 1,
                'email addresses that are not written as one' => 1,
                'requests not to be solicited' => 1,
            ]);
    });

    it('refuses all email for a person only when Neon CRM sends them none', function (array $preferences, bool $refuses) {
        $this->neon->replace('companies', [])->replace('individuals', [[...NeonCrmRecords::individuals()[2], ...$preferences]]);

        expect(neonCrmRows(ImportType::Constituents)[0]['do_not_email'] ?? 'no')->toBe($refuses ? 'yes' : 'no');
    })->with([
        'email declined' => [['consent' => ['email' => 'DECLINED'], 'email1OptOut' => false], true],
        'out of campaigns, and sent no system email' => [['email1OptOut' => true, 'sendSystemEmail' => false], true],
        'out of campaigns alone' => [['email1OptOut' => true, 'sendSystemEmail' => true], false],
        'sent no system email alone' => [['email1OptOut' => false, 'sendSystemEmail' => false], false],
        'only text messages declined' => [['consent' => ['sms' => 'DECLINED'], 'email1OptOut' => false], false],
    ]);

    it('leaves out an address DonorOS could not keep, and counts it', function (array $address, string $what) {
        $person = NeonCrmRecords::individuals()[2];
        $person['primaryContact']['addresses'] = [[...$person['primaryContact']['addresses'][0], ...$address]];
        $this->neon->replace('companies', [])->replace('individuals', [$person]);

        expect(neonCrmRows(ImportType::Constituents)[0])->not->toHaveKeys(['address_line1', 'city', 'country'])
            ->and(neonCrmLeftOut(ImportType::Constituents)[$what] ?? 0)->toBe(1);
    })->with([
        'no street' => [['addressLine1' => '', 'addressLine2' => null], 'postal addresses with no street'],
        'a country no one knows' => [['country' => ['id' => '999', 'name' => 'Freedonia']], 'postal addresses in a country DonorOS does not recognize'],
    ]);

    it('knows a country by the names Neon CRM may give it', function (string $name, string $code) {
        $person = NeonCrmRecords::individuals()[2];
        $person['primaryContact']['addresses'][0]['country'] = ['id' => '1', 'name' => $name];
        $this->neon->replace('companies', [])->replace('individuals', [$person]);

        expect(neonCrmRows(ImportType::Constituents)[0]['country'])->toBe($code);
    })->with([['United States', 'US'], ['United Kingdom', 'GB'], ['Côte d\'Ivoire', 'CI'], ['Serbia', 'RS'], ['Kenya', 'KE'], ['UK', 'GB'], ['ca', 'CA']]);

    it('leaves out an account that was merged into another, and one that is gone', function () {
        $this->neon->merge('1002', '1001')->refuse('GET /accounts/1005', 404);

        expect(array_column(neonCrmRows(ImportType::Constituents), 'legacy_id'))->toBe(['998', '1001', '1003'])
            ->and(neonCrmLeftOut(ImportType::Constituents))
            ->toHaveKey('accounts merged into another, which is brought over', 1)
            ->toHaveKey('accounts deleted while they were read', 1);
    });

    it('counts the households beyond the first a person belongs to', function () {
        $this->neon->with('households', [['id' => '502', 'name' => 'Vale and Sons', 'contacts' => [['accountId' => '1001']]]]);

        expect(neonCrmRows(ImportType::Constituents)[1]['household_key'])->toBe('501')
            ->and(neonCrmLeftOut(ImportType::Constituents))->toHaveKey('households beyond the first that a person belongs to', 1);
    });

    it('says how many accounts Neon CRM lists that its search does not find', function () {
        $this->neon->whileRead = function (FakeNeonCrm $neon, string $request): void {
            if ($request === 'GET /accounts') {
                // The search has answered. The list now holds two companies that it did not give.
                $neon->replace('companies', [...NeonCrmRecords::companies(), ['accountId' => '1'], ['accountId' => '2']]);
            } elseif ($request !== 'GET /accounts/search/searchFields') {
                $neon->replace('companies', NeonCrmRecords::companies());
            }
        };

        expect(neonCrm()->page(ImportType::Constituents, null)->leftOut)->toHaveKey('accounts that Neon CRM lists and its search does not find', 2);
    });

    it('reads each payment received as a gift, those toward a pledge among them', function () {
        expect(neonCrmRows(ImportType::Gifts))->toBe([
            [
                'legacy_gift_id' => '3006', 'constituent_legacy_id' => '998', 'amount' => '5000.0', 'gift_date' => '2023-09-30', 'payment_method' => 'ach', 'fund_legacy_id' => '11',
            ],
            // What Neon CRM holds is not deductible is the value of what the donor received.
            [
                'legacy_gift_id' => '3002', 'constituent_legacy_id' => '1001', 'amount' => '250.1', 'gift_date' => '2024-12-20', 'payment_method' => 'card', 'fund_legacy_id' => '11', 'campaign_legacy_id' => '23',
                'memo' => 'Purpose: Holiday meals.', 'fair_market_value' => '40.00', 'anonymous' => 'yes',
            ],
            [
                'legacy_gift_id' => '3001', 'constituent_legacy_id' => '1001', 'amount' => '1000.0', 'gift_date' => '2025-05-02', 'payment_method' => 'check', 'check_number' => '4471', 'fund_legacy_id' => '12', 'campaign_legacy_id' => '21',
                'memo' => "Given at the spring breakfast.\nIn memory of Rosa Vale.", 'soft_credit_legacy_id' => '1002', 'soft_credit_amount' => '1000.0',
            ],
            // Two payments of one donation, each on the day it was received. The first keeps the donation's ID.
            ['legacy_gift_id' => '3004', 'constituent_legacy_id' => '1002', 'amount' => '60.0', 'gift_date' => '2025-06-10', 'payment_method' => 'cash', 'fund_legacy_id' => '11'],
            ['legacy_gift_id' => '3004-9005', 'constituent_legacy_id' => '1002', 'amount' => '40.0', 'gift_date' => '2025-07-10', 'payment_method' => 'cash', 'fund_legacy_id' => '11'],
            // A payment toward a pledge, which goes where the pledge says.
            [
                'legacy_gift_id' => '3011', 'constituent_legacy_id' => '1003', 'amount' => '1000.0', 'gift_date' => '2025-03-01', 'payment_method' => 'ach', 'fund_legacy_id' => '12', 'campaign_legacy_id' => '21',
                'soft_credit_legacy_id' => '1001', 'soft_credit_amount' => '1000.0',
            ],
            // Neon CRM records what was given in kind beside an amount of nothing.
            ['legacy_gift_id' => '3005', 'constituent_legacy_id' => '1003', 'amount' => '1250', 'gift_date' => '2025-04-18', 'payment_method' => 'in_kind', 'fund_legacy_id' => '11', 'asset_description' => 'Ten cases of canned goods'],
            // Neon CRM does not say how much was refunded, so DonorOS sets it aside.
            ['legacy_gift_id' => '3007', 'constituent_legacy_id' => '1005', 'amount' => '80.0, partly refunded', 'gift_date' => '2025-08-01', 'payment_method' => 'card', 'fund_legacy_id' => '11'],
        ])
            ->and(neonCrmLeftOut(ImportType::Gifts))->toBe([
                'payments not received: pending, scheduled, failed, or canceled' => 2,
                'payments refunded in full or lost to a dispute' => 1,
                'pledges, which are promises and not gifts' => 1,
                'recurring gift schedules' => 2,
                'soft credits beyond the one DonorOS keeps, or for more than the gift' => 1,
                'soft credits on pledges, events, memberships, and gifts not brought over' => 1,
                "soft credits to the gift's own donor" => 1,
            ]);
    });

    it('takes a payment for a gift only when it was received', function (string $payment, string $donation, ?string $amount) {
        $rows = rowsOfDonation($this->neon, '20.0', [['id' => '9100', 'amount' => FakeNeonCrm::number('20.0'), 'paymentStatus' => $payment, 'tenderType' => 1]], ['status' => $donation]);

        expect($rows[0]['amount'] ?? null)->toBe($amount);
    })->with([
        'received' => ['Succeeded', 'Succeeded', '20.0'],
        'received while the rest is to come' => ['Succeeded', 'Pending', '20.0'],
        'pending' => ['Pending', 'Pending', null],
        'processing' => ['Processing', 'Pending', null],
        'failed' => ['Failed', 'Failed', null],
        'in error' => ['Error', 'Failed', null],
        'scheduled' => ['Scheduled', 'Pending', null],
        'canceled' => ['Canceled', 'Canceled', null],
        'deferred' => ['Deferred', 'Deferred', null],
        'held for review' => ['Held_for_Review', 'Pending', null],
        'refunded' => ['Refunded', 'Refunded', null],
        'lost to a dispute' => ['Dispute_Lost', 'Succeeded', null],
        'refunded in part' => ['Partially_Refunded', 'Succeeded', '20.0, partly refunded'],
        'received, for a donation that was refunded' => ['Succeeded', 'Refunded', '20.0, received for a donation marked refunded'],
        'received, for a donation that was canceled' => ['Succeeded', 'Canceled', '20.0, received for a donation marked canceled'],
        'a status that is new' => ['Settling', 'Succeeded', '20.0, with a payment status DonorOS does not know'],
    ]);

    it('reads a donation again when the list gives it without its payments', function () {
        $this->neon->hidesPayments = true;

        expect(array_column(neonCrmRows(ImportType::Gifts), 'amount', 'legacy_gift_id'))->toBe([
            '3006' => '5000.0', '3002' => '250.1', '3001' => '1000.0', '3004' => '60.0', '3004-9005' => '40.0', '3011' => '1000.0', '3005' => '1250', '3007' => '80.0, partly refunded',
        ])
            ->and($this->neon->countOf('GET /donations/{id}'))->toBe(8);
    });

    it('takes a donation with no payments by its own status', function (string $status, ?string $amount) {
        expect(rowsOfDonation($this->neon, '20.0', [], ['status' => $status])[0]['amount'] ?? null)->toBe($amount);
    })->with([['Succeeded', '20.0'], ['Pending', null], ['Refunded', null], ['', '20.0, with no payment status']]);

    it('counts a donation of nothing, and one whose payments are partly received', function () {
        $rows = rowsOfDonation($this->neon, '30.0', [
            ['id' => '9100', 'amount' => FakeNeonCrm::number('0.0'), 'paymentStatus' => 'Succeeded', 'tenderType' => 1],
            ['id' => '9101', 'amount' => FakeNeonCrm::number('10.0'), 'paymentStatus' => 'Succeeded', 'tenderType' => 1, 'receivedDate' => '2025-04-04T00:00:00Z'],
            ['id' => '9102', 'amount' => FakeNeonCrm::number('20.0'), 'paymentStatus' => 'Scheduled', 'tenderType' => 1],
        ]);

        expect(array_column($rows, 'amount', 'legacy_gift_id'))->toBe(['4001-9101' => '10.0'])
            ->and(neonCrmLeftOut(ImportType::Gifts))
            ->toHaveKey('donations with an amount of zero', 1)
            ->toHaveKey('payments not received: pending, scheduled, failed, or canceled', 1);
    });

    it('never gives two payments of a donation one ID, which would make them parts of one gift', function () {
        $payment = ['amount' => FakeNeonCrm::number('10.0'), 'paymentStatus' => 'Succeeded', 'tenderType' => 1];

        expect(array_column(rowsOfDonation($this->neon, '30.0', [$payment, $payment, $payment]), 'legacy_gift_id'))->toBe(['4001', '4001-payment-2', '4001-payment-3']);
    });

    it('spreads what the donor received in return over the payments, and never past one of them', function () {
        $rows = rowsOfDonation($this->neon, '100.0', [
            ['id' => '9100', 'amount' => FakeNeonCrm::number('30.0'), 'paymentStatus' => 'Succeeded', 'tenderType' => 1],
            ['id' => '9101', 'amount' => FakeNeonCrm::number('70.0'), 'paymentStatus' => 'Succeeded', 'tenderType' => 1],
        ], ['craInfo' => ['advantageAmount' => FakeNeonCrm::number('45.5')]]);

        expect(array_column($rows, 'fair_market_value'))->toBe(['30.00', '15.50']);
    });

    it('reads how a payment was made from its tender, and from its details when the tender is the organization\'s own', function (string $tender, array $details, string $method) {
        $this->neon->replace('tenders', [['id' => 70, 'name' => $tender]]);

        expect(rowsOfDonation($this->neon, '20.0', [['id' => '9100', 'amount' => FakeNeonCrm::number('20.0'), 'paymentStatus' => 'Succeeded', 'tenderType' => 70, ...$details]])[0]['payment_method'])->toBe($method);
    })->with([
        ['Cash', [], 'cash'],
        ['Check', [], 'check'],
        ['E-Check/ACH', [], 'ach'],
        ['Wire Transfer', [], 'ach'],
        ['Credit Card (Offline-No Charge)', [], 'card'],
        ['In-Kind', [], 'in_kind'],
        ['DAFpay', [], 'daf'],
        ['Stock Gift', [], 'stock'],
        ['PayPal', [], 'other'],
        ['Gift Card', [], 'other'],
        ['Coach Fund Drive', [], 'other'],
        ['Lockbox', ['check' => ['checkNumber' => '88']], 'check'],
        ['Tap to Pay', ['creditCardOnline' => ['cardNumberLastFour' => '4242']], 'card'],
    ]);

    it('never takes a pledge or a payment toward one for a donation too', function () {
        // Neon CRM numbers them with its donations, and its reference does not say whether its lists keep them apart.
        $this->neon->with('donations', [
            NeonCrmRecords::donation('3010', '1003', '2025-02-01', '3000.0', []),
            NeonCrmRecords::donation('3011', '1003', '2025-03-01', '1000.0', []),
        ]);

        expect(array_count_values(array_column(neonCrmRows(ImportType::Gifts), 'legacy_gift_id'))['3011'])->toBe(1)
            ->and(array_column(neonCrmRows(ImportType::Gifts), 'legacy_gift_id'))->not->toContain('3010');
    });

    it('reads a donation with the account that gave it, whoever else it is listed for', function () {
        $this->neon->with('donations', [['listedFor' => '1002', ...NeonCrmRecords::donations()[0]]])
            ->with('pledges', [['listedFor' => '1001', ...NeonCrmRecords::pledges()[0]]]);
        $counts = array_count_values(array_column(neonCrmRows(ImportType::Gifts), 'legacy_gift_id'));

        expect([$counts['3001'], $counts['3011']])->toBe([1, 1])
            ->and(neonCrmLeftOut(ImportType::Gifts))->toHaveKey('donations and pledges listed for an account that did not give them, read with the one that did', 2);
    });

    it('reads completed activities as notes about each account they name, with who entered them', function () {
        expect(neonCrmRows(ImportType::Notes))->toBe([
            [
                'legacy_id' => '999-1001', 'constituent_legacy_id' => '1001', 'occurred_on' => '2025-05-12', 'type' => 'call', 'subject' => 'Thanked for the renovation gift',
                'body' => "Written in Neon CRM by Dana Whitfield.\nActivity type: Phone Call.\n\nHe asked for a tour of the new kitchen.",
            ],
            // A user known only by a number is not named.
            ['legacy_id' => '7003-1002', 'constituent_legacy_id' => '1002', 'occurred_on' => '2025-06-03', 'type' => 'meeting', 'subject' => 'Kitchen tour', 'body' => "Activity type: Site Visit.\n\nBoth were there."],
            ['legacy_id' => '7003-1003', 'constituent_legacy_id' => '1003', 'occurred_on' => '2025-06-03', 'type' => 'meeting', 'subject' => 'Kitchen tour', 'body' => "Activity type: Site Visit.\n\nBoth were there."],
        ])
            ->and(neonCrmLeftOut(ImportType::Notes))->toBe(['activities that are not completed' => 1, 'activities with no subject and no text' => 1])
            ->and(json_encode(neonCrmPages(ImportType::Notes)))->not->toContain('Send the tour dates');
    });

    it('leaves out an activity that is still to come, or names no account', function () {
        $this->travelTo('2025-07-01 12:00:00');
        $this->neon->replace('activities', [
            NeonCrmRecords::activity('7010', '1001', '2025-07-02', 'Completed', 'Lunch', ''),
            NeonCrmRecords::activity('7011', '', '2025-06-02', 'Completed', 'Planning', ''),
            NeonCrmRecords::activity('7012', '1001', '2025-06-02', 'In Progress', 'Golf tournament', '', ['customStatus' => ['id' => '5', 'name' => 'Completed'], 'activityType' => ['name' => 'Tournament']]),
        ]);

        expect(array_map(fn (array $row): array => [$row['legacy_id'], $row['type']], neonCrmRows(ImportType::Notes)))->toBe([['7012-1001', 'note']])
            ->and(neonCrmLeftOut(ImportType::Notes))->toBe(['activities that are not completed' => 1, 'activities that name no account' => 1]);
    });

    it('names only fields an import reads', function (ImportType $type) {
        $keys = array_map(fn ($field): string => $field->key, app(ImportFieldCatalog::class)->fields($type));

        expect(array_diff(neonCrm()->fields($type), $keys))->toBe([]);
    })->with([ImportType::Funds, ImportType::Campaigns, ImportType::Constituents, ImportType::Gifts, ImportType::Notes]);

    it('hands over no value it has not named a field for', function (ImportType $type) {
        $named = array_fill_keys(neonCrm()->fields($type), true);

        foreach (neonCrmPages($type) as $page) {
            foreach ($page->rows as $row) {
                expect(array_diff_key($row, $named))->toBe([]);
            }
        }
    })->with([ImportType::Funds, ImportType::Campaigns, ImportType::Constituents, ImportType::Gifts, ImportType::Notes]);
});

describe('reading a page at a time', function () {
    it('gives the same records however few are read on a page', function (ImportType $type) {
        $whole = [neonCrmRows($type), neonCrmLeftOut($type)];

        // One request at a time, a page handed over after each, and one donation on each page of an account's.
        config(['donoros-neon-crm.at_once' => 1, 'donoros-neon-crm.seconds_per_page' => 0, 'donoros-neon-crm.page_size' => 2]);
        $this->neon->listSize = 1;

        expect(count(neonCrmPages($type)))->toBeGreaterThan(1)
            ->and([neonCrmRows($type), neonCrmLeftOut($type)])->toBe($whole);
    })->with([ImportType::Campaigns, ImportType::Constituents, ImportType::Gifts, ImportType::Notes]);

    it('hands a page over once its time is up, and carries on from there', function () {
        $this->freezeTime();
        config(['donoros-neon-crm.at_once' => 1]);
        $this->neon->whileRead = function (FakeNeonCrm $neon, string $request): void {
            if (preg_match('#^GET /accounts/\d+$#', $request) === 1) {
                test()->travel(7)->seconds();
            }
        };

        expect(array_map(fn (SourcePage $page): array => array_column($page->rows, 'legacy_id'), neonCrmPages(ImportType::Constituents)))->toBe([['998', '1001'], ['1002', '1003'], ['1005']]);
    });

    it('asks for the records after the last one read, so that one deleted before it moves nothing', function (ImportType $type, string $kind, string $first, array $expected) {
        config(['donoros-neon-crm.at_once' => 1, 'donoros-neon-crm.seconds_per_page' => 0, 'donoros-neon-crm.page_size' => 2]);
        $searched = 0;
        $this->neon->whileRead = function (FakeNeonCrm $neon, string $request) use (&$searched, $kind, $first): void {
            if (str_ends_with($request, '/search') && ++$searched === 2) {
                $neon->delete($kind, $first);
            }
        };

        expect(array_column(neonCrmRows($type), 'legacy_id'))->toBe($expected);
    })->with([
        'accounts' => [ImportType::Constituents, 'individuals', '998', ['998', '1001', '1002', '1003', '1005']],
        'activities' => [ImportType::Notes, 'activities', '999', ['999-1001', '7003-1002', '7003-1003']],
    ]);

    it('finds that Neon CRM compares IDs as text, which would pass records over', function () {
        config(['donoros-neon-crm.at_once' => 1, 'donoros-neon-crm.seconds_per_page' => 0]);
        $this->neon->comparesAsText = true;

        // As text, 1001 does not come after 998.
        expect(fn () => neonCrmPages(ImportType::Constituents))->toThrow(ImportSourceChangedException::class, 'Neon CRM holds 5 accounts up to the last one read, and 1 were read, so some were passed over.');
    });

    it('stops when an ID is not one, or comes out of order', function () {
        $this->neon->with('individuals', [['accountId' => '998']]);

        expect(fn () => neonCrm()->page(ImportType::Constituents, null))->toThrow(RuntimeException::class, 'Neon CRM did not give the IDs of its accounts in order');
    });

    it('stops with the reason when Neon CRM cannot be searched by ID', function (ImportType $type, string $what) {
        $this->neon->idNames = ['accounts' => 'Reference Number', 'activities' => 'Reference Number'];

        try {
            neonCrmPages($type);
            $this->fail('A search by something other than the ID was taken for one.');
        } catch (ImportSourceUnavailableException $exception) {
            expect($exception->getMessage())->toStartWith("Neon CRM does not offer a search of its {$what} by a range of IDs")
                ->and($exception->retryAfterSeconds)->toBeNull();
        }
    })->with([[ImportType::Constituents, 'accounts'], [ImportType::Gifts, 'accounts'], [ImportType::Notes, 'activities']]);

    it('uses the name Neon CRM gives the ID', function () {
        $this->neon->idNames['accounts'] = 'accountId';

        expect(neonCrmRows(ImportType::Constituents))->toHaveCount(5);
    });

    it('reads the gifts again from the start when a donation was deleted from a page already read', function () {
        $this->neon->listSize = 1;
        $this->neon->whileRead = function (FakeNeonCrm $neon, string $request): void {
            if ($request === 'GET /accounts/1001/donations' && count(array_keys($neon->sent, $request, true)) === 2) {
                $neon->delete('donations', '3002');
            }
        };

        expect(fn () => neonCrmPages(ImportType::Gifts))->toThrow(ImportSourceChangedException::class, 'Neon CRM said an account has 2 donations, and 1 were read, so they changed in Neon CRM while they were read.');
    });

    it('reads the gifts again from the start when a soft credit was passed over', function () {
        config(['donoros-neon-crm.at_once' => 1, 'donoros-neon-crm.page_size' => 2]);
        $this->neon->whileRead = function (FakeNeonCrm $neon, string $request): void {
            if ($request === 'GET /softCredits' && count(array_keys($neon->sent, $request, true)) === 2) {
                $neon->delete('softCredits', '61');
            }
        };

        expect(fn () => neonCrmPages(ImportType::Gifts))->toThrow(ImportSourceChangedException::class, 'Neon CRM said it held 5 soft credits, and 4 were read');
    });

    it('reads the soft credits again when the cache has let them go, and carries on from where it stood', function () {
        $whole = neonCrmRows(ImportType::Gifts);
        config(['donoros-neon-crm.at_once' => 1, 'donoros-neon-crm.seconds_per_page' => 0]);
        $rows = [];
        $cursor = null;
        $pages = 0;

        do {
            $page = neonCrm()->page(ImportType::Gifts, $cursor);
            $rows = [...$rows, ...$page->rows];
            $cursor = $page->next;

            if (++$pages === 4) {
                Cache::flush();
            }
        } while ($cursor !== null && $pages < 100);

        expect(array_column($rows, 'legacy_gift_id'))->toBe(array_column($whole, 'legacy_gift_id'))
            ->and(array_column($rows, 'soft_credit_legacy_id'))->toContain('1002');
    });

    it('keeps nothing of a donor in a cursor', function () {
        config(['donoros-neon-crm.at_once' => 1, 'donoros-neon-crm.seconds_per_page' => 0]);
        $this->neon->listSize = 1;

        foreach (neonCrm()->recordTypes() as $type) {
            foreach (neonCrmPages($type) as $page) {
                expect((string) json_encode($page->next))->not->toMatch('/Vale|Okafor|Anand|Larkspur|@|donoros-neon-key/');
            }
        }
    });

    it('makes no more requests to one endpoint at once than it is told', function () {
        $asked = [...array_fill(0, 5, 'GET /accounts/{id}'), 'GET /campaigns', 'GET /campaigns'];

        expect(NeonCrmApi::rounds($asked, 3))->toBe([[0, 1, 2, 5, 6], [3, 4]])
            ->and(NeonCrmApi::rounds($asked, 1))->toBe([[0, 5], [1, 6], [2], [3], [4]]);
    });
});

describe('when Neon CRM cannot be read', function () {
    it('waits when it has asked too often', function (array $headers, int $wait, string $message) {
        $this->neon->failNext(429, $headers);

        try {
            neonCrm()->page(ImportType::Funds, null);
            $this->fail('A request Neon CRM refused was taken for an answer.');
        } catch (ImportSourceUnavailableException $exception) {
            expect($exception->retryAfterSeconds)->toBe($wait)
                ->and($exception->getMessage())->toBe($message);
        }
    })->with([
        'for the seconds it says' => [['Retry-After' => '120'], 120, 'Neon CRM has taken as many requests as it allows for now. Reading carries on in about 2 minutes.'],
        'a minute when it does not say' => [[], 60, 'Neon CRM has taken as many requests as it allows for now. Reading carries on in about 1 minute.'],
        'never longer than DonorOS waits on its own' => [['Retry-After' => '7200'], 900, 'Neon CRM has taken as many requests as it allows for now. Reading carries on in about 120 minutes.'],
    ]);

    it('hands over nothing when one of several requests fails, and asks again in a minute', function (Closure $fail) {
        $this->neon->whileRead = function (FakeNeonCrm $neon, string $request) use ($fail): void {
            if ($request === 'GET /accounts/1001') {
                $neon->whileRead = null;
                $fail($neon);
            }
        };

        try {
            neonCrm()->page(ImportType::Constituents, null);
            $this->fail('A failed request was taken for an answer.');
        } catch (ImportSourceUnavailableException $exception) {
            expect($exception->retryAfterSeconds)->toBe(60);
        }
    })->with([
        'no connection' => [fn (FakeNeonCrm $neon) => $neon->dropNext()],
        'an error of its own' => [fn (FakeNeonCrm $neon) => $neon->failNext(503)],
        'too many at once' => [fn (FakeNeonCrm $neon) => $neon->failNext(429)],
    ]);

    it('says what was refused, and waits for a person', function (int $status, string $message) {
        $this->neon->refuse('GET /properties/funds', $status);

        try {
            neonCrm()->page(ImportType::Funds, null);
            $this->fail('A refusal was taken for an answer.');
        } catch (ImportSourceUnavailableException $exception) {
            expect($exception->getMessage())->toBe($message)
                ->and($exception->retryAfterSeconds)->toBeNull();
        }
    })->with([
        'the credentials' => [401, 'Neon CRM refused the organization ID or the API key. Check EXT_NEON_CRM_ORG_ID and EXT_NEON_CRM_API_KEY, and carry on.'],
        'a permission' => [403, 'Neon CRM did not allow [GET /properties/funds]. An API key may read what its user may: give the user of EXT_NEON_CRM_API_KEY permission to read it in Neon CRM, and carry on.'],
        'the version' => [410, 'Neon CRM no longer answers version 2.12 of its API, which this extension is written for. A newer release of DonorOS is needed to read it.'],
    ]);

    it('names a refused request without the ID in it', function () {
        $this->neon->refuse('GET /accounts/1001/donations', 403);

        expect(fn () => neonCrmPages(ImportType::Gifts))->toThrow(ImportSourceUnavailableException::class, 'Neon CRM did not allow [GET /accounts/{id}/donations].');
    });

    it('never repeats what Neon CRM answered', function (int $status, string $body, string $message) {
        $this->neon->failNext($status, [], $body);

        try {
            neonCrm()->page(ImportType::Funds, null);
            $this->fail('An answer that could not be used was taken for records.');
        } catch (RuntimeException $exception) {
            expect($exception->getMessage())->toBe($message)
                ->and($exception->getPrevious())->toBeNull();
        }
    })->with([
        'a refused request' => [400, '[{"code":"1060","message":"Unknown field for Marcus Vale, marcus.vale@example.org"}]', 'Neon CRM refused [GET /properties/funds] with status 400.'],
        // The key is not sent on to wherever it leads.
        'a redirect' => [302, 'Marcus Vale', 'Neon CRM refused [GET /properties/funds] with status 302.'],
        'not JSON' => [200, '<html>Marcus Vale</html>', 'Neon CRM answered [GET /properties/funds] with something other than the records it was asked for.'],
        'no list' => [200, '{"message": "Marcus Vale"}', 'Neon CRM answered [GET /properties/funds] with something other than the records it was asked for.'],
    ]);

    it('puts no credential or donor in an exception, wherever reading fails', function () {
        $body = '{"message":"Marcus Vale, marcus.vale@example.org"}';
        $caught = [];

        foreach ([400, 401, 403, 404, 410, 429, 500] as $status) {
            foreach (neonCrm()->recordTypes() as $type) {
                $this->neon->failNext($status, [], $body);

                try {
                    neonCrm()->page($type, null);
                } catch (Throwable $exception) {
                    $caught[] = (string) $exception->getMessage();
                }
            }
        }

        expect($caught)->toHaveCount(35)
            ->and(implode("\n", $caught))->not->toMatch('/Vale|@|donoros-neon-key|riverside/');
    });

    it('stops when a list does not say how long it is', function () {
        $this->neon->whileRead = function (FakeNeonCrm $neon, string $request): void {
            if ($request === 'GET /payments/tenders') {
                $neon->whileRead = null;
                $neon->failNext(200, [], '{"softCredits":[]}');
            }
        };

        expect(fn () => neonCrmPages(ImportType::Gifts))->toThrow(RuntimeException::class, 'Neon CRM answered [GET /softCredits] with something other than the records it was asked for.');
    });

    it('is not connected until both settings are made, and says what to set', function (string $missing) {
        config(["donoros-neon-crm.{$missing}" => ' ']);

        expect(neonCrm()->isConnected())->toBeFalse()
            ->and(neonCrm()->connectionSettings()->variables)->toBe(['EXT_NEON_CRM_ORG_ID', 'EXT_NEON_CRM_API_KEY'])
            ->and(fn () => neonCrm()->page(ImportType::Funds, null))->toThrow(ImportSourceUnavailableException::class, 'Neon CRM is not connected. Set EXT_NEON_CRM_ORG_ID and EXT_NEON_CRM_API_KEY, and carry on.')
            ->and($this->neon->sent)->toBe([]);
    })->with(['org_id', 'api_key']);

    it('reads from the address it is given', function () {
        config(['donoros-neon-crm.api_url' => 'https://trial.neoncrm.example/v2/']);

        expect(fn () => neonCrm()->page(ImportType::Funds, null))->toThrow(StrayRequestException::class, 'https://trial.neoncrm.example/v2/properties/funds');
    });
});

describe('testing the connection', function () {
    it('names the organization the key reads, and says which version it asks for', function () {
        expect(neonCrm()->testConnection())->toEqual(new ConnectionCheck(true, 'Connected to Riverside Food Bank in Neon CRM.'))
            ->and($this->neon->sent)->toBe(['GET /properties/organizationProfile'])
            ->and($this->neon->headers[0]['Authorization'])->toBe(['Basic '.base64_encode('riverside:donoros-neon-key')])
            ->and($this->neon->headers[0]['NEON-API-VERSION'])->toBe(['2.12']);
    });

    it('never throws, whatever Neon CRM answers', function (Closure $fail, string $message) {
        $fail($this->neon);

        expect(neonCrm()->testConnection())->toEqual(new ConnectionCheck(false, $message));
    })->with([
        'a refused key' => [fn () => config(['donoros-neon-crm.api_key' => 'another key']), 'Neon CRM refused the organization ID or the API key. Check EXT_NEON_CRM_ORG_ID and EXT_NEON_CRM_API_KEY, and carry on.'],
        'no connection' => [fn (FakeNeonCrm $neon) => $neon->dropNext(), 'Neon CRM could not be reached. DonorOS asks again in a minute.'],
        'an answer that is not JSON' => [fn (FakeNeonCrm $neon) => $neon->failNext(200, [], '<html></html>'), 'Neon CRM answered in a way DonorOS did not expect. Check EXT_NEON_CRM_API_URL.'],
        'an address with nothing there' => [fn (FakeNeonCrm $neon) => $neon->failNext(404), 'Neon CRM answered in a way DonorOS did not expect. Check EXT_NEON_CRM_API_URL.'],
    ]);
});

describe('only reading', function () {
    it('makes no request but those that read, and has a use for each', function () {
        foreach (neonCrm()->recordTypes() as $type) {
            neonCrmPages($type);
        }

        $this->neon->hidesPayments = true;
        neonCrmPages(ImportType::Gifts);
        neonCrm()->testConnection();

        expect(array_values(array_unique($this->neon->endpoints())))->toEqualCanonicalizing(NeonCrmApi::READS);
    });

    it('posts only a search', function () {
        expect(array_values(array_filter(NeonCrmApi::READS, fn (string $request): bool => ! str_starts_with($request, 'GET '))))->toBe(['POST /accounts/search', 'POST /activities/search']);
    });

    it('refuses any other request before it is sent', function (string $method, string $path) {
        expect(fn () => NeonCrmApi::mustRead($method, $path))->toThrow(LogicException::class, 'This source only reads.');
    })->with([
        'recording a donation' => ['POST', '/donations'],
        'changing an account' => ['PATCH', '/accounts/1001'],
        'replacing an account' => ['PUT', '/accounts/1001'],
        'deleting an activity' => ['DELETE', '/activities/7001'],
        'refunding a payment' => ['POST', '/payments/9001/refund'],
        'a read made with another verb' => ['POST', '/properties/funds'],
        'reading what it does not read' => ['GET', '/accounts/1001/memberships'],
    ]);

    it('hands over no detail of a card or a bank account', function () {
        $handedOver = (string) json_encode(neonCrmPages(ImportType::Gifts));

        expect($handedOver)->toContain('4471')
            ->and($handedOver)->not->toContain('4242')
            ->and($handedOver)->not->toContain('000987654321')
            ->and($handedOver)->not->toContain('000123456789')
            ->and($handedOver)->not->toContain('Example Bank');
    });
});
