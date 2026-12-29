<?php

declare(strict_types=1);

use App\Contracts\Imports\Data\SourcePage;
use App\Enums\ImportType;
use App\Exceptions\ImportSourceChangedException;
use App\Exceptions\ImportSourceUnavailableException;
use App\Services\Imports\ImportFieldCatalog;
use App\Services\Imports\ImportSourceManager;
use DonorOS\DonorPerfect\Api\DonorPerfectApi;
use DonorOS\DonorPerfect\DonorPerfectSource;
use DonorOS\DonorPerfect\Mapping\Codes;
use DonorOS\DonorPerfect\Mapping\Record;
use DonorOS\DonorPerfect\Testing\DonorPerfectRecords;
use DonorOS\DonorPerfect\Testing\FakeDonorPerfect;
use Illuminate\Support\Facades\Http;

/*
 * DonorPerfect as a source: what each kind of record becomes, how each
 * table is read a page at a time over the API and from exported files, and
 * what happens when DonorPerfect cannot be read. DonorPerfect is never
 * reached: FakeDonorPerfect answers as its API does.
 */

function donorPerfect(): DonorPerfectSource
{
    $source = app(ImportSourceManager::class)->find(DonorPerfectSource::KEY);

    expect($source)->toBeInstanceOf(DonorPerfectSource::class);

    return $source;
}

/**
 * Every page of a kind, read to the end. The cursor goes through JSON, as
 * the run that keeps it does.
 *
 * @return list<SourcePage>
 */
function donorPerfectPages(ImportType $type): array
{
    $pages = [];
    $cursor = null;

    do {
        $page = donorPerfect()->page($type, $cursor);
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
function donorPerfectRows(ImportType $type): array
{
    return array_values(array_map(
        fn (array $row): array => array_filter($row, fn (string $value): bool => $value !== ''),
        array_merge(...array_map(fn (SourcePage $page): array => $page->rows, donorPerfectPages($type))),
    ));
}

/**
 * What every page of a kind left out, added up.
 *
 * @return array<string, int>
 */
function donorPerfectLeftOut(ImportType $type): array
{
    $counts = [];

    foreach (donorPerfectPages($type) as $page) {
        foreach ($page->leftOut as $what => $count) {
            $counts[$what] = ($counts[$what] ?? 0) + $count;
        }
    }

    ksort($counts);

    return $counts;
}

/**
 * Add one gift to a table that holds no other, and read it.
 *
 * @param  array<string, string>  $values
 * @return array<string, string>
 */
function donorPerfectGift(FakeDonorPerfect $fake, array $values): array
{
    $gift = [...$fake->records('dpgift')[0], 'reference' => '', 'gift_narrative' => '', 'rcpt_date' => '', ...$values];
    $fake->replace('dpgift', [$gift]);

    return donorPerfectRows(ImportType::Gifts)[0] ?? [];
}

/**
 * One code of an organization's lists, with every column DonorPerfect keeps.
 *
 * @return array<string, string>
 */
function donorPerfectCode(string $field, string $code, string $description): array
{
    return ['field_name' => $field, 'code' => $code, 'description' => $description, 'inactive' => 'N', 'goal' => '', 'start_date' => '', 'end_date' => ''];
}

beforeEach(function () {
    $this->donorperfect = DonorPerfectRecords::install();
});

describe('what each kind becomes', function () {
    it('reads General Ledger codes as funds, and tells two of one name apart', function () {
        expect(donorPerfectRows(ImportType::Funds))->toBe([
            ['legacy_id' => 'FOOD', 'name' => 'Food Pantry (FOOD)', 'code' => 'FOOD', 'gl_code' => 'FOOD', 'active' => 'yes'],
            ['legacy_id' => 'FOOD19', 'name' => 'Food Pantry (FOOD19)', 'code' => 'FOOD19', 'gl_code' => 'FOOD19', 'active' => 'no'],
            ['legacy_id' => 'GEN', 'name' => 'General Operating', 'code' => 'GEN', 'gl_code' => 'GEN', 'active' => 'yes'],
        ]);
    });

    it('has a fund for every code a gift names, whatever its case, on the list of codes or not', function () {
        $gift = $this->donorperfect->records('dpgift')[0];
        $this->donorperfect->replace('dpgift', [[...$gift, 'gl_code' => 'food'], [...$gift, 'gift_id' => '2020', 'gl_code' => 'Old']]);

        expect(array_column(donorPerfectRows(ImportType::Funds), 'name', 'legacy_id'))->toBe(['FOOD' => 'Food Pantry (FOOD)', 'FOOD19' => 'Food Pantry (FOOD19)', 'GEN' => 'General Operating', 'OLD' => 'Old'])
            ->and(array_column(donorPerfectRows(ImportType::Gifts), 'fund_legacy_id'))->toBe(['FOOD', 'OLD']);
    });

    it('reads a solicitation as a campaign within each campaign its gifts name', function () {
        expect(donorPerfectRows(ImportType::Campaigns))->toBe([
            ['legacy_id' => 'C-ANNUAL', 'name' => 'Annual Fund', 'starts_on' => '2025-01-01', 'ends_on' => '2025-12-31', 'goal' => '50000.00', 'active' => 'yes'],
            // A goal of nothing is no goal.
            ['legacy_id' => 'C-CAPITAL', 'name' => 'Building Campaign', 'active' => 'no'],
            // No gift names this one.
            ['legacy_id' => 'S-LUNCH', 'name' => 'Fall Luncheon', 'active' => 'no'],
            ['legacy_id' => 'C-ANNUAL/S-SPRING', 'name' => 'Spring Appeal', 'parent_legacy_id' => 'C-ANNUAL', 'goal' => '10000.00', 'active' => 'yes'],
            // Used with a campaign and without one: each has a name of its own, and its goal is given to neither.
            ['legacy_id' => 'S-WEB', 'name' => 'Website', 'active' => 'yes'],
            ['legacy_id' => 'C-ANNUAL/S-WEB', 'name' => 'Website (Annual Fund)', 'parent_legacy_id' => 'C-ANNUAL', 'active' => 'yes'],
        ]);
    });

    it('names a campaign for every one a gift names, on the list of codes or not', function () {
        $this->donorperfect->replace('dpcodes', []);

        $campaigns = array_column(donorPerfectRows(ImportType::Campaigns), 'name', 'legacy_id');
        $named = array_filter(array_column(donorPerfectRows(ImportType::Gifts), 'campaign_legacy_id'));

        expect($campaigns)->toBe(['C-ANNUAL' => 'ANNUAL', 'C-ANNUAL/S-SPRING' => 'SPRING', 'S-WEB' => 'WEB', 'C-ANNUAL/S-WEB' => 'WEB (ANNUAL)'])
            ->and(array_diff($named, array_keys($campaigns)))->toBe([]);
    });

    it('gives each campaign a name of its own', function (string $solicitation, array $gifts, array $names) {
        $this->donorperfect->replace('dpcodes', [
            donorPerfectCode('CAMPAIGN', 'ANNUAL', 'Annual Fund'),
            donorPerfectCode('CAMPAIGN', 'SPRING', 'Spring Appeal'),
            donorPerfectCode('SOLICIT_CODE', 'SP', $solicitation),
        ]);
        $gift = $this->donorperfect->records('dpgift')[0];
        $this->donorperfect->replace('dpgift', array_map(fn (string $campaign, int $at): array => [...$gift, 'gift_id' => (string) (2001 + $at), 'campaign' => $campaign, 'solicit_code' => 'SP'], $gifts, array_keys($gifts)));

        $campaigns = array_column(donorPerfectRows(ImportType::Campaigns), 'name', 'legacy_id');

        expect($campaigns)->toBe(['C-ANNUAL' => 'Annual Fund', 'C-SPRING' => 'Spring Appeal', ...$names]);
    })->with([
        'used in one campaign' => ['Mailing', ['ANNUAL'], ['C-ANNUAL/S-SP' => 'Mailing']],
        'used in two campaigns' => ['Mailing', ['ANNUAL', 'SPRING'], ['C-ANNUAL/S-SP' => 'Mailing (Annual Fund)', 'C-SPRING/S-SP' => 'Mailing (Spring Appeal)']],
        'used in a campaign and alone' => ['Mailing', ['ANNUAL', ''], ['S-SP' => 'Mailing', 'C-ANNUAL/S-SP' => 'Mailing (Annual Fund)']],
        'used in the campaign it is named as' => ['Spring appeal', ['SPRING'], ['C-SPRING/S-SP' => 'Spring appeal (solicitation)']],
        'named as a campaign it is not used in' => ['Spring Appeal', ['ANNUAL'], ['C-ANNUAL/S-SP' => 'Spring Appeal (Annual Fund)']],
        'named as a campaign, and used everywhere' => ['Spring Appeal', ['ANNUAL', 'SPRING', ''], [
            'S-SP' => 'Spring Appeal (solicitation, no campaign)', 'C-ANNUAL/S-SP' => 'Spring Appeal (Annual Fund)', 'C-SPRING/S-SP' => 'Spring Appeal (solicitation)',
        ]],
        'as long as a name can be' => [str_repeat('a', 255), ['ANNUAL', ''], ['S-SP' => str_repeat('a', 255), 'C-ANNUAL/S-SP' => str_repeat('a', 241).' (Annual Fund)']],
    ]);

    it('reads a couple in one record as two people, and keeps each wish, address, and way to reach a donor', function () {
        expect(donorPerfectRows(ImportType::Constituents))->toBe([
            [
                'legacy_id' => '1001', 'type' => 'individual', 'prefix' => 'Mr.', 'first_name' => 'Marcus', 'last_name' => 'Castellano', 'household_key' => '1001', 'household_role' => 'primary',
                'email' => 'castellano@example.org', 'other_emails' => 'marcus@work.example', 'phone' => '(555) 012-3400', 'other_phones' => '(555) 012-3401',
                'address_line1' => '219 Oak Hill Drive', 'address_line2' => 'Unit 2', 'city' => 'Springfield', 'region' => 'OR', 'postal_code' => '97478', 'country' => 'US',
            ],
            [
                'legacy_id' => '1001-2', 'type' => 'individual', 'prefix' => 'Mrs.', 'first_name' => 'Elena', 'last_name' => 'Castellano', 'household_key' => '1001', 'household_role' => 'spouse',
                'address_line1' => '219 Oak Hill Drive', 'address_line2' => 'Unit 2', 'city' => 'Springfield', 'region' => 'OR', 'postal_code' => '97478', 'country' => 'US',
            ],
            [
                'legacy_id' => '1002', 'type' => 'organization', 'organization_name' => 'Riverbend Community Foundation', 'phone' => '(555) 014-0100',
                'address_line1' => '1 Riverbend Plaza', 'city' => 'Eugene', 'region' => 'OR', 'postal_code' => '97401', 'country' => 'US',
            ],
            [
                'legacy_id' => '1003', 'type' => 'individual', 'prefix' => 'Ms.', 'first_name' => 'June', 'last_name' => 'Okafor',
                'address_line1' => '7 Alder Street', 'city' => 'Salem', 'region' => 'OR', 'postal_code' => '97301', 'country' => 'US',
                // The organization's own field, in a table beside the donor's.
                'do_not_mail' => 'yes', 'deceased' => 'yes',
            ],
            // No mail for a bad address is not a wish, and the address is not brought over.
            ['legacy_id' => '1004', 'type' => 'individual', 'first_name' => 'Priya', 'last_name' => 'Natarajan', 'email' => 'priya@example.org'],
            // No mail for a missing ZIP code is not a wish either. The street was on the second line.
            ['legacy_id' => '1005', 'type' => 'individual', 'first_name' => 'Daniel', 'last_name' => 'Whitlock', 'address_line1' => '14 Mill Lane', 'city' => 'York', 'country' => 'GB', 'do_not_email' => 'yes'],
        ])
            ->and(donorPerfectLeftOut(ImportType::Constituents))->toBe(['email addresses that are not valid' => 1, 'postal addresses marked as bad' => 1]);
    });

    it('reads money given as gifts, a split gift as the parts of one, and leaves every other line out by name', function () {
        expect(donorPerfectRows(ImportType::Gifts))->toBe([
            [
                'legacy_gift_id' => '2001', 'constituent_legacy_id' => '1001', 'amount' => '1000.00', 'currency' => 'USD', 'gift_date' => '2025-03-15', 'payment_method' => 'check', 'check_number' => '1042',
                'fund_legacy_id' => 'FOOD', 'campaign_legacy_id' => 'C-ANNUAL/S-SPRING', 'memo' => 'For the new freezer', 'acknowledged' => 'yes', 'soft_credit_legacy_id' => '1004', 'soft_credit_amount' => '400.00',
            ],
            [
                'legacy_gift_id' => '2002', 'constituent_legacy_id' => '1002', 'amount' => '150.10', 'currency' => 'USD', 'gift_date' => '2025-04-02', 'payment_method' => 'check', 'check_number' => '77',
                'fund_legacy_id' => 'FOOD', 'campaign_legacy_id' => 'C-ANNUAL', 'soft_credit_legacy_id' => '1003',
            ],
            [
                'legacy_gift_id' => '2002', 'constituent_legacy_id' => '1002', 'amount' => '99.90', 'currency' => 'USD', 'gift_date' => '2025-04-02', 'payment_method' => 'check', 'check_number' => '77',
                'fund_legacy_id' => 'GEN', 'campaign_legacy_id' => 'C-ANNUAL', 'soft_credit_legacy_id' => '1003',
            ],
            // A card's reference is not a check number.
            ['legacy_gift_id' => '2007', 'constituent_legacy_id' => '1001', 'amount' => '100.00', 'currency' => 'USD', 'gift_date' => '2025-02-05', 'payment_method' => 'card', 'fund_legacy_id' => 'GEN', 'campaign_legacy_id' => 'S-WEB'],
            ['legacy_gift_id' => '2008', 'constituent_legacy_id' => '1004', 'amount' => '50.00', 'currency' => 'USD', 'gift_date' => '2025-05-01', 'payment_method' => 'other', 'fund_legacy_id' => 'GEN', 'campaign_legacy_id' => 'C-ANNUAL/S-WEB'],
            // What a gift in kind is worth is not something the donor received.
            ['legacy_gift_id' => '2012', 'constituent_legacy_id' => '1002', 'amount' => '1250.00', 'currency' => 'USD', 'gift_date' => '2025-06-01', 'payment_method' => 'in_kind', 'fund_legacy_id' => 'FOOD', 'memo' => 'Ten cases of canned goods', 'asset_description' => 'Ten cases of canned goods'],
            ['legacy_gift_id' => '2013', 'constituent_legacy_id' => '1003', 'amount' => '75.50', 'currency' => 'USD', 'gift_date' => '2025-06-07', 'payment_method' => 'cash', 'fair_market_value' => '25.00', 'anonymous' => 'yes'],
        ])
            ->and(donorPerfectLeftOut(ImportType::Gifts))->toBe([
                'adjustments, already in the gifts\' amounts' => 1,
                'earlier amounts of adjusted gifts' => 1,
                'failed payments' => 1,
                'gifts of $0.00' => 1,
                'pledges' => 1,
                'soft credits DonorOS has no place for' => 2,
            ]);
    });

    it('reads contacts and then narratives as notes, and leaves out a mailing and what is still to be done', function () {
        expect(donorPerfectRows(ImportType::Notes))->toBe([
            ['legacy_id' => 'C-3001', 'constituent_legacy_id' => '1001', 'occurred_on' => '2025-04-20', 'type' => 'call', 'subject' => 'Phone Call', 'body' => "Recorded in DonorPerfect by JLEE.\n\nThanked them for the freezer.\nThey would like a tour."],
            ['legacy_id' => 'C-3002', 'constituent_legacy_id' => '1002', 'occurred_on' => '2025-05-06', 'type' => 'meeting', 'subject' => 'Meeting', 'body' => 'Walked through the pantry.'],
            ['legacy_id' => 'D-1001', 'constituent_legacy_id' => '1001', 'occurred_on' => '2024-04-18', 'type' => 'note', 'subject' => 'Narrative from DonorPerfect', 'body' => 'Met the director at the 2012 open house.'],
        ])
            ->and(donorPerfectLeftOut(ImportType::Notes))->toBe(['contacts still to be done' => 1, 'contacts with no comment, such as mailings' => 1]);
    });

    it('names only fields DonorOS has', function () {
        foreach (donorPerfect()->recordTypes() as $type) {
            $known = app(ImportFieldCatalog::class)->keys($type);

            expect(array_diff(donorPerfect()->fields($type), $known))->toBe([])
                ->and(array_diff(array_keys(donorPerfect()->headerPresets($type)), $known))->toBe([]);

            foreach (donorPerfectPages($type) as $page) {
                foreach ($page->rows as $row) {
                    expect(array_diff(array_keys($row), donorPerfect()->fields($type)))->toBe([]);
                }
            }
        }
    });
});

it('matches the columns of an exported file that is uploaded by hand', function (ImportType $type, array $headers, array $matched) {
    $suggested = array_flip(app(ImportFieldCatalog::class)->suggest($type, $headers, donorPerfect()->headerPresets($type)));

    expect(array_map(fn (int $column): string => $headers[$column], $suggested))->toEqual($matched);
})->with([
    'gifts' => [
        ImportType::Gifts,
        ['GIFT_ID', 'DONOR_ID', 'AMOUNT', 'GIFT_DATE', 'GIFT_TYPE', 'REFERENCE', 'GL_CODE', 'GL_CODE_DESCR', 'CAMPAIGN', 'SOLICIT_CODE_DESCR', 'GIFT_NARRATIVE'],
        [
            'legacy_gift_id' => 'GIFT_ID', 'constituent_legacy_id' => 'DONOR_ID', 'amount' => 'AMOUNT', 'gift_date' => 'GIFT_DATE', 'payment_method' => 'GIFT_TYPE', 'check_number' => 'REFERENCE',
            'fund' => 'GL_CODE_DESCR', 'campaign' => 'SOLICIT_CODE_DESCR', 'memo' => 'GIFT_NARRATIVE',
        ],
    ],
    'donors' => [
        ImportType::Constituents,
        ['DONOR_ID', 'TITLE', 'FIRST_NAME', 'LAST_NAME', 'EMAIL', 'HOME_PHONE', 'MOBILE_PHONE', 'ADDRESS', 'CITY', 'STATE', 'ZIP', 'NOMAIL', 'NO_EMAIL'],
        [
            'legacy_id' => 'DONOR_ID', 'prefix' => 'TITLE', 'first_name' => 'FIRST_NAME', 'last_name' => 'LAST_NAME', 'email' => 'EMAIL', 'phone' => 'HOME_PHONE', 'other_phones' => 'MOBILE_PHONE',
            'address_line1' => 'ADDRESS', 'city' => 'CITY', 'region' => 'STATE', 'postal_code' => 'ZIP', 'do_not_mail' => 'NOMAIL', 'do_not_email' => 'NO_EMAIL',
        ],
    ],
]);

describe('people in one record', function () {
    it('splits a first name that names two people', function (string $firstName, string $title, array $people) {
        $this->donorperfect->replace('dp', [[...$this->donorperfect->records('dp')[0], 'first_name' => $firstName, 'title' => $title]]);

        expect(array_map(fn (array $row): array => [$row['legacy_id'], $row['prefix'] ?? '', $row['first_name'], $row['last_name']], donorPerfectRows(ImportType::Constituents)))->toBe($people);
    })->with([
        'with an ampersand' => ['Marcus & Elena', '', [['1001', '', 'Marcus', 'Castellano'], ['1001-2', '', 'Elena', 'Castellano']]],
        'with no space around it' => ['Marcus&Elena', '', [['1001', '', 'Marcus', 'Castellano'], ['1001-2', '', 'Elena', 'Castellano']]],
        'with one title' => ['Marcus AND Elena', 'Dr.', [['1001', 'Dr.', 'Marcus', 'Castellano'], ['1001-2', '', 'Elena', 'Castellano']]],
        'with a name of two words' => ['Mary Ann and Joe', 'Mrs. & Mr.', [['1001', 'Mrs.', 'Mary Ann', 'Castellano'], ['1001-2', 'Mr.', 'Joe', 'Castellano']]],
        'one person whose name holds the letters' => ['Alexander Roland', 'Mr.', [['1001', 'Mr.', 'Alexander Roland', 'Castellano']]],
        // More than two are left for a person to sort out.
        'three people' => ['Marcus, Elena, and Sam', '', [['1001', '', 'Marcus, Elena, and Sam', 'Castellano']]],
        'three people joined' => ['Marcus & Elena & Sam', '', [['1001', '', 'Marcus & Elena & Sam', 'Castellano']]],
    ]);

    it('does not guess which of two people has died', function () {
        $this->donorperfect->replace('dpudf', [['donor_id' => '1001', 'deceased' => 'Y']]);

        expect(array_filter(array_column(donorPerfectRows(ImportType::Constituents), 'deceased')))->toBe([])
            ->and(donorPerfectLeftOut(ImportType::Constituents))->toHaveKey('deceased marks on a record of two people', 1);
    });

    it('keeps an organization whole, whatever its name holds', function () {
        $this->donorperfect->replace('dp', [[...$this->donorperfect->records('dp')[1], 'first_name' => 'Vale and Sons', 'last_name' => 'Hardware']]);

        expect(array_map(fn (array $row): array => [$row['type'], $row['organization_name']], donorPerfectRows(ImportType::Constituents)))->toBe([['organization', 'Vale and Sons Hardware']]);
    });
});

describe('a donor marked for no mail', function () {
    it('takes the organization at its word on what a reason means, and the code only where nothing describes it', function (string $code, string $meaning, bool $isAWish, bool $hasAddress) {
        $this->donorperfect->replace('dpcodes', [donorPerfectCode('NOMAIL_REASON', $code, $meaning)]);
        $this->donorperfect->replace('dp', [[...$this->donorperfect->records('dp')[2], 'nomail' => 'Y', 'nomail_reason' => $code]]);

        $donor = donorPerfectRows(ImportType::Constituents)[0];

        expect(isset($donor['do_not_mail']))->toBe($isAWish)
            ->and(isset($donor['address_line1']))->toBe($hasAddress);
    })->with([
        'a bad address' => ['BA', 'Bad Address', false, false],
        'a bad address, in other words' => ['X1', 'Wrong addr', false, false],
        'a bad address by its code alone' => ['BA', '', false, false],
        'a bad address described by its code' => ['ba', 'BA', false, false],
        'no forwarding address by its code alone' => ['FA', '', false, false],
        'a missing ZIP code' => ['NZ', 'No Zip Code', false, true],
        'an incomplete address' => ['X2', 'Incomplete Address', false, true],
        'a missing ZIP code by its code alone' => ['NZ', '', false, true],
        'a wish under the code for a bad address' => ['BA', 'Board asked for none', true, true],
        'a wish under the code for no forwarding address' => ['FA', 'Family asked for none', true, true],
        'a wish under the code for a missing ZIP code' => ['NZ', 'Newsletter only', true, true],
        'a code that says nothing' => ['X3', '', true, true],
    ]);
});

describe('gifts one at a time', function () {
    it('reads how a gift was paid from what its code means', function (string $code, string $meaning, string $method) {
        expect(Codes::paymentMethod($code, $meaning))->toBe($method);
    })->with([
        ['CK', 'Check', 'check'], ['CK', '', 'check'], ['ck', '', 'check'], ['EC', 'E-Check', 'ach'], ['ACH', 'ACH', 'ach'], ['W', 'Wire Transfer', 'ach'],
        ['CC', 'Credit Card', 'card'], ['V', 'Visa', 'card'], ['CA', 'Cash', 'cash'], ['CAPP', 'Cash App', 'other'], ['IK', 'In Kind', 'in_kind'], ['GK', 'Gift-in-Kind', 'in_kind'],
        ['STK', 'Stocks', 'stock'], ['DC', 'Donor Advised Fund Check', 'daf'], ['PAYPAL', 'PayPal', 'other'], ['ZZ', '', 'other'], ['', '', ''],
    ]);

    it('hands over a negative amount as it is, for DonorOS to set aside with its reason', function () {
        expect(donorPerfectGift($this->donorperfect, ['amount' => '-45.5'])['amount'])->toBe('-45.50');
    });

    it('describes a gift of stock that DonorPerfect does not describe', function () {
        $this->donorperfect->with('dpcodes', [['field_name' => 'GIFT_TYPE', 'code' => 'STK', 'description' => 'Stock', 'inactive' => 'N']]);

        expect(donorPerfectGift($this->donorperfect, ['gift_type' => 'STK', 'fmv' => '20']))
            ->toMatchArray(['payment_method' => 'stock', 'asset_description' => 'Stock', 'fair_market_value' => '20.00']);
    });

    it('keeps a long check reference in the memo', function () {
        $reference = str_repeat('7', 33);

        expect(donorPerfectGift($this->donorperfect, ['reference' => $reference, 'gift_narrative' => 'Two checks']))
            ->not->toHaveKey('check_number')
            ->toHaveKey('memo', "Two checks\nReference: {$reference}");
    });

    it('credits each part of a split gift once, and counts a credit for only some of it', function () {
        $credit = fn (string $id, string $donor, string $amount, string $gift): array => [...$this->donorperfect->records('dpgift')[4], 'gift_id' => $id, 'donor_id' => $donor, 'amount' => $amount, 'glink' => $gift];
        $this->donorperfect->replace('dpgift', [...array_slice($this->donorperfect->records('dpgift'), 1, 4), $credit('2018', '1004', '10', '2002'), $credit('2019', '1005', '20', '2003')]);

        expect(array_map(fn (array $row): array => [$row['soft_credit_legacy_id'], $row['soft_credit_amount'] ?? 'its own'], donorPerfectRows(ImportType::Gifts)))->toBe([['1003', 'its own'], ['1003', 'its own']])
            ->and(donorPerfectLeftOut(ImportType::Gifts))->toBe(['soft credits DonorOS has no place for' => 2]);
    });

    it('gives an adjusted gift the ID it had at first, however often it was adjusted', function (array $lines, array $ids) {
        $lines = array_map(fn (array $line): array => [...$this->donorperfect->records('dpgift')[0], 'glink' => '', 'alink' => '', ...$line], $lines);
        $this->donorperfect->replace('dpgift', $lines);

        expect(array_column(donorPerfectRows(ImportType::Gifts), 'legacy_gift_id'))->toBe($ids);
    })->with([
        'once' => [[['gift_id' => '10', 'record_type' => 'A'], ['gift_id' => '12', 'alink' => '10']], ['10']],
        'twice' => [[['gift_id' => '10', 'record_type' => 'A'], ['gift_id' => '12', 'record_type' => 'A', 'alink' => '10'], ['gift_id' => '14', 'alink' => '12']], ['10']],
        'one whose first line is gone' => [[['gift_id' => '12', 'alink' => '10']], ['10']],
        'a split gift, by its main gift' => [
            [['gift_id' => '10', 'record_type' => 'A'], ['gift_id' => '20', 'record_type' => 'M', 'alink' => '10'], ['gift_id' => '21', 'split_gift' => 'Y', 'glink' => '20'], ['gift_id' => '22', 'split_gift' => 'Y', 'glink' => '20']],
            ['10', '10'],
        ],
        'a link to a gift that still stands' => [[['gift_id' => '10'], ['gift_id' => '12', 'alink' => '10']], ['10', '12']],
        'links that lead round in a circle' => [[['gift_id' => '10', 'record_type' => 'A', 'alink' => '11'], ['gift_id' => '11', 'record_type' => 'A', 'alink' => '10'], ['gift_id' => '12', 'alink' => '11']], ['10']],
    ]);

    it('takes the words that stand for a split in place of a code for no code', function () {
        $gift = [...$this->donorperfect->records('dpgift')[0], 'gl_code' => 'SEE_SPLIT', 'campaign' => 'ANNUAL', 'solicit_code' => 'See_Split'];
        $this->donorperfect->replace('dpgift', [$gift])->with('dpcodes', [['field_name' => 'GL_CODE', 'code' => 'SEE_SPLIT', 'description' => 'See split', 'inactive' => 'N']]);

        expect(donorPerfectRows(ImportType::Gifts)[0])->toMatchArray(['campaign_legacy_id' => 'C-ANNUAL'])->not->toHaveKey('fund_legacy_id')
            ->and(json_encode([donorPerfectRows(ImportType::Funds), donorPerfectRows(ImportType::Campaigns)]))->not->toContain('SEE')->not->toContain('See');
    });

    it('counts a kind of line it does not know, and never takes it for a gift', function () {
        $this->donorperfect->replace('dpgift', [[...$this->donorperfect->records('dpgift')[0], 'record_type' => 'Q']]);

        expect(donorPerfectRows(ImportType::Gifts))->toBe([])
            ->and(donorPerfectLeftOut(ImportType::Gifts))->toBe(['lines of a kind DonorOS does not know' => 1]);
    });
});

it('reads an amount as exact text, however it is written', function (string $written, string $amount) {
    expect((new Record(['AMOUNT' => $written]))->amount('amount'))->toBe($amount);
})->with([
    ['999', '999.00'], ['999.9', '999.90'], ['$1,234.56', '1234.56'], ['-25', '-25.00'], ['($25.00)', '-25.00'], ['99.9900', '99.99'], ['0', '0.00'],
    // Not an amount DonorOS keeps: it comes back whole, for the row to be set aside.
    ['12.345', '12.345'], ['about 5', 'about 5'], ['', ''],
]);

describe('reading over the API', function () {
    it('reads a page at a time, in order of the IDs, and says how many there are', function () {
        config(['donoros-donorperfect.page_size' => 2]);
        $pages = donorPerfectPages(ImportType::Gifts);

        expect($pages[0]->total)->toBe(17)
            ->and(count($pages))->toBe(10)
            ->and(array_filter($this->donorperfect->sent, fn (string $sent): bool => str_starts_with($sent, 'SELECT TOP 1 * FROM dpgift')))->toHaveCount(2)
            ->and(end($this->donorperfect->sent))->toContain('WHERE t.gift_id > 2017 ORDER BY t.gift_id');
    });

    it('reads the same rows whatever the size of a page', function (int $size) {
        $kinds = [ImportType::Constituents, ImportType::Gifts, ImportType::Notes];
        $all = array_map(fn (ImportType $type): array => [donorPerfectRows($type), donorPerfectLeftOut($type)], $kinds);
        config(['donoros-donorperfect.page_size' => $size]);

        expect(array_map(fn (ImportType $type): array => [donorPerfectRows($type), donorPerfectLeftOut($type)], $kinds))->toBe($all);
    })->with([1, 2, 3, 5]);

    it('passes over none and reads none twice when records are added and deleted while it reads', function () {
        config(['donoros-donorperfect.page_size' => 2]);
        $this->donorperfect->whileRead = function (FakeDonorPerfect $fake, string $statement): void {
            if (str_contains($statement, 't.donor_id > 1002')) {
                // A donor already read goes, and a new one comes.
                $fake->replace('dp', [...array_slice($fake->records('dp'), 1), ...(count($fake->records('dp')) === 5 ? [[...$fake->records('dp')[3], 'donor_id' => '1010']] : [])]);
                $fake->whileRead = null;
            }
        };

        expect(array_values(array_unique(array_column(donorPerfectRows(ImportType::Constituents), 'legacy_id'))))->toBe(['1001', '1001-2', '1002', '1003', '1004', '1005', '1010']);
    });

    it('asks only for the columns the organization has', function () {
        $without = ['nocall', 'nomail_reason', 'middle_name', 'narrative'];
        $this->donorperfect->replace('dp', array_map(fn (array $donor): array => array_diff_key($donor, array_flip($without)), $this->donorperfect->records('dp')))
            ->replace('dpudf', []);

        expect(donorPerfectRows(ImportType::Constituents))->toHaveCount(6)
            ->and(donorPerfectRows(ImportType::Notes))->toHaveCount(2);
    });

    it('reads an organization that has no gifts yet, or no contacts', function () {
        $this->donorperfect->replace('dpgift', [])->replace('dpcontact', []);

        expect(donorPerfectPages(ImportType::Gifts))->toHaveCount(1)
            ->and(array_column(donorPerfectRows(ImportType::Notes), 'legacy_id'))->toBe(['D-1001']);
    });

    it('stops when records come out of order, rather than pass one over', function () {
        $records = "<result><record><field name='donor_id' id='donor_id' value='9'/></record><record><field name='donor_id' id='donor_id' value='4'/></record></result>";
        $page = donorPerfect()->page(ImportType::Constituents, null);
        $this->donorperfect->failNext(200, body: $records);

        expect(fn () => donorPerfect()->page(ImportType::Constituents, ['position' => ['after' => '0', 'columns' => ['t' => ['donor_id'], 'u' => []]], 'meanings' => []]))
            ->toThrow(RuntimeException::class, 'in the order asked for')
            ->and($page->rows)->toHaveCount(6);
    });

    it('reads text with accents, and with characters XML cannot hold', function () {
        $body = "<result><record><field name='donor_id' id='donor_id' value='7'/><field name='last_name' id='last_name' value='Nu\xF1ez&#x1F; \x02'/></record></result>";
        $this->donorperfect->failNext(200, body: $body);

        $records = app(DonorPerfectApi::class)->select('SELECT TOP 1 donor_id, last_name FROM dp');

        expect($records[0]->text('last_name'))->toBe('Nuñez');
    });
});

describe('when DonorPerfect cannot be read', function () {
    it('says that the API may be closed, and that the exported files can be read instead', function () {
        $this->donorperfect->refuseKey();

        try {
            donorPerfect()->page(ImportType::Constituents, null);
            $this->fail('The read should have stopped.');
        } catch (ImportSourceUnavailableException $exception) {
            expect($exception->getMessage())->toContain('Its API may be closed')->toContain('exported files')
                ->and($exception->retryAfterSeconds)->toBeNull();
        }

        expect(donorPerfect()->testConnection()->ok)->toBeFalse();
    });

    it('waits and asks again when DonorPerfect is down', function (Closure $fail) {
        $fail($this->donorperfect);

        try {
            donorPerfect()->page(ImportType::Constituents, null);
            $this->fail('The read should have stopped.');
        } catch (ImportSourceUnavailableException $exception) {
            expect($exception->retryAfterSeconds)->toBe(300);
        }
    })->with([
        'it cannot be reached' => [fn (FakeDonorPerfect $fake) => $fake->dropNext()],
        'it answers with an error' => [fn (FakeDonorPerfect $fake) => $fake->failNext(503)],
        'it sends the request to a page about its status' => [fn (FakeDonorPerfect $fake) => $fake->failNext(302, ['Location' => 'https://status.example/'])],
        'it answers with a page for people' => [fn (FakeDonorPerfect $fake) => $fake->failNext(200, body: '<html><body>We will be back soon.</body></html>')],
        'it answers with nothing' => [fn (FakeDonorPerfect $fake) => $fake->failNext(200)],
        'it has had too many requests' => [fn (FakeDonorPerfect $fake) => $fake->failNext(429)],
    ]);

    it('stops at a refusal that comes with a status of success', function () {
        $this->donorperfect->failNext(200, body: "<result><field name='success' id='success' reason='User not authorized' value='false'/></result>");

        expect(fn () => donorPerfect()->page(ImportType::Constituents, null))->toThrow(ImportSourceUnavailableException::class, 'DonorPerfect refused to read its records.');
    });

    it('never puts the key, a statement, or an answer in an exception', function (Closure $fail) {
        $fail($this->donorperfect);

        try {
            donorPerfect()->page(ImportType::Constituents, null);
            $this->fail('The read should have stopped.');
        } catch (Throwable $exception) {
            expect($exception->getPrevious())->toBeNull();

            foreach ([FakeDonorPerfect::API_KEY, urldecode(FakeDonorPerfect::API_KEY), 'SELECT', 'Castellano'] as $kept) {
                expect($exception->getMessage())->not->toContain($kept);
            }
        }
    })->with([
        'no connection' => [fn (FakeDonorPerfect $fake) => $fake->dropNext()],
        'a status it does not explain' => [fn (FakeDonorPerfect $fake) => $fake->failNext(418, body: 'Castellano')],
        'a refusal' => [fn (FakeDonorPerfect $fake) => $fake->failNext(200, body: "<result><field name='success' reason='SELECT Castellano' value='false'/></result>")],
        'a closed API' => [fn (FakeDonorPerfect $fake) => $fake->failNext(403, body: 'Castellano')],
    ]);

    it('sends the key exactly as DonorPerfect gave it, and encodes only the statement', function (string $key) {
        config(['donoros-donorperfect.api_key' => $key]);

        donorPerfect()->testConnection();
        Http::assertSent(fn ($request): bool => str_contains($request->url(), "apikey={$key}&action=SELECT%20"));
    })->with(['encoded' => ['donoros%2Btest%2Fkey%3D%3D'], 'not encoded' => ['donoros+test/key==']]);

    it('is not connected until a key or a folder is set, and says which to set', function () {
        config(['donoros-donorperfect.api_key' => ' ']);

        expect(donorPerfect()->isConnected())->toBeFalse()
            ->and(donorPerfect()->testConnection())->ok->toBeFalse()->message->toContain('EXT_DONORPERFECT_API_KEY')->toContain('EXT_DONORPERFECT_EXPORT_PATH');
    });
});

describe('reading exported files', function () {
    it('reads the same records from the files as over the API', function (int $size) {
        $overApi = array_map(fn (ImportType $type): array => [donorPerfectRows($type), donorPerfectLeftOut($type)], ImportType::cases());
        $asked = count($this->donorperfect->sent);

        DonorPerfectRecords::export(DonorPerfectRecords::folder());
        config(['donoros-donorperfect.page_size' => $size]);

        expect(array_map(fn (ImportType $type): array => [donorPerfectRows($type), donorPerfectLeftOut($type)], ImportType::cases()))->toBe($overApi)
            ->and($this->donorperfect->sent)->toHaveCount($asked)
            ->and(donorPerfect()->testConnection())->ok->toBeTrue()->message->toBe("Reading DonorPerfect's exported files: 5 donors, 17 gift lines, 4 contacts.");
    })->with([250, 2]);

    it('takes donors, funds, and campaigns from a gift file that describes them', function () {
        $overApi = [donorPerfectRows(ImportType::Constituents), donorPerfectRows(ImportType::Gifts)];
        DonorPerfectRecords::exportGiftsAlone(DonorPerfectRecords::folder());

        expect([donorPerfectRows(ImportType::Constituents), donorPerfectRows(ImportType::Gifts)])->toBe($overApi)
            ->and(donorPerfectRows(ImportType::Funds))->toBe([
                ['legacy_id' => 'FOOD', 'name' => 'Food Pantry', 'code' => 'FOOD', 'gl_code' => 'FOOD'],
                ['legacy_id' => 'GEN', 'name' => 'General Operating', 'code' => 'GEN', 'gl_code' => 'GEN'],
            ])
            ->and(array_column(donorPerfectRows(ImportType::Campaigns), 'name', 'legacy_id'))->toBe([
                'C-ANNUAL' => 'Annual Fund', 'C-ANNUAL/S-SPRING' => 'Spring Appeal', 'S-WEB' => 'Website', 'C-ANNUAL/S-WEB' => 'Website (Annual Fund)',
            ]);
    });

    it('refuses a gift file that cannot tell a pledge from a gift', function () {
        DonorPerfectRecords::exportGiftsAlone(DonorPerfectRecords::folder(), without: ['record_type']);

        expect(donorPerfect()->testConnection())->ok->toBeFalse()->message->toContain('gifts.csv has no RECORD_TYPE column');
    });

    it('reads again from the beginning when a file changes while it is read', function () {
        $folder = DonorPerfectRecords::folder();
        DonorPerfectRecords::export($folder);
        config(['donoros-donorperfect.page_size' => 2]);
        $first = donorPerfect()->page(ImportType::Gifts, null);

        DonorPerfectRecords::write("{$folder}/dpgift.csv", array_slice(DonorPerfectRecords::tables()['dpgift'], 1));

        expect(fn () => donorPerfect()->page(ImportType::Gifts, $first->next))->toThrow(ImportSourceChangedException::class)
            ->and(donorPerfect()->page(ImportType::Gifts, null)->total)->toBe(16);
    });

    it('says which two files hold one record', function () {
        $folder = DonorPerfectRecords::folder();
        DonorPerfectRecords::export($folder);
        DonorPerfectRecords::write("{$folder}/older-gifts.csv", array_slice(DonorPerfectRecords::tables()['dpgift'], 0, 1));

        expect(donorPerfect()->testConnection())->ok->toBeFalse()->message->toContain('dpgift.csv and older-gifts.csv both hold gift_id 2001');
    });

    it('names the files it does not read, and counts the lines with no ID', function () {
        $folder = DonorPerfectRecords::folder();
        DonorPerfectRecords::export($folder);
        DonorPerfectRecords::write("{$folder}/dpaddress.csv", [['address_id' => '1', 'donor_id' => '1001', 'last_name' => 'Castellano']]);
        DonorPerfectRecords::write("{$folder}/totals.csv", [['total' => '1']]);
        // The dates a pledge is due: more than one line for a gift.
        DonorPerfectRecords::write("{$folder}/dppledge.csv", [['gift_id' => '2006', 'due' => '1/5/2025'], ['gift_id' => '2006', 'due' => '2/5/2025']]);
        DonorPerfectRecords::write("{$folder}/dpcontactudf.csv", [['contact_id' => '3001', 'donor_id' => '1001', 'room' => 'B']]);
        DonorPerfectRecords::write("{$folder}/dpcontact.csv", [...DonorPerfectRecords::tables()['dpcontact'], ['contact_id' => '', 'donor_id' => '1001']]);

        expect(donorPerfect()->testConnection()->message)->toEndWith('Not read: dpaddress.csv, dpcontactudf.csv, totals.csv, dppledge.csv.')
            ->and(donorPerfectLeftOut(ImportType::Notes))->toHaveKey('lines of a file with no ID', 1);
    });

    it('says what is wrong with a folder it cannot use', function (Closure $prepare, string $message) {
        $prepare();

        expect(donorPerfect()->isConnected())->toBeTrue()
            ->and(donorPerfect()->testConnection())->ok->toBeFalse()->message->toContain($message)
            ->and(fn () => donorPerfect()->page(ImportType::Gifts, null))->toThrow(ImportSourceUnavailableException::class, $message);
    })->with([
        'one that is not there' => [fn () => config(['donoros-donorperfect.export_path' => '/nowhere/at/all']), 'cannot read the folder'],
        'an empty one' => [fn () => DonorPerfectRecords::folder(), 'holds no CSV file'],
        'one with no donors and no gifts' => [fn () => DonorPerfectRecords::export(DonorPerfectRecords::folder(), ['dpcodes', 'dpcontact']), 'is a donor or gift file'],
        'an empty file' => [fn () => touch(DonorPerfectRecords::folder().'/dpgift.csv'), 'dpgift.csv in the folder of exported files is empty'],
        'a line with too many values' => [fn () => file_put_contents(DonorPerfectRecords::folder().'/dp.csv', "DONOR_ID,LAST_NAME\n1,Vale,extra\n"), 'more values than the file has columns'],
    ]);

    it('reads quoted values, lines within them, and text in either encoding', function () {
        $folder = DonorPerfectRecords::folder();
        file_put_contents("{$folder}/donors.CSV", "\u{FEFF}Donor ID,First Name,Last Name,Address\r\n12,\"Ann \"\"Annie\"\"\",Nu\xF1ez,\"1 Elm\r\nUnit 4\"\r\n\r\n3,Theo,Vale,\r\n");

        // In order of their IDs, and not of the file.
        expect(array_map(fn (array $row): array => [$row['legacy_id'], $row['first_name'], $row['last_name'], $row['address_line1'] ?? ''], donorPerfectRows(ImportType::Constituents)))->toBe([
            ['3', 'Theo', 'Vale', ''],
            ['12', 'Ann "Annie"', 'Nuñez', "1 Elm\r\nUnit 4"],
        ]);
    });
});
