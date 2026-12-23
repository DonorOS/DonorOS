<?php

declare(strict_types=1);

use App\Contracts\Imports\Data\SourcePage;
use App\Contracts\Payments\Data\ConnectionCheck;
use App\Enums\ImportType;
use App\Exceptions\ImportSourceChangedException;
use App\Exceptions\ImportSourceUnavailableException;
use App\Services\Imports\ImportFieldCatalog;
use App\Services\Imports\ImportSourceManager;
use DonorOS\Givebutter\Api\GivebutterApi;
use DonorOS\Givebutter\GivebutterSource;
use DonorOS\Givebutter\Mapping\Record;
use DonorOS\Givebutter\Reading\ReadPosition;
use DonorOS\Givebutter\Testing\FakeGivebutter;
use DonorOS\Givebutter\Testing\GivebutterRecords;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Http\Client\StrayRequestException;

/*
 * Givebutter as a source: what each kind of record becomes, how each list
 * is read a page at a time, and what happens when Givebutter cannot be
 * read, or its records change while they are read. Givebutter is never
 * reached: FakeGivebutter answers as its published reference says it does.
 */

function givebutter(): GivebutterSource
{
    $source = app(ImportSourceManager::class)->find(GivebutterSource::KEY);

    expect($source)->toBeInstanceOf(GivebutterSource::class);

    return $source;
}

/**
 * Every page of a kind, read to the end.
 *
 * @return list<SourcePage>
 */
function givebutterPages(ImportType $type): array
{
    $pages = [];
    $cursor = null;

    do {
        $page = givebutter()->page($type, $cursor);
        $pages[] = $page;
        // A cursor is kept with the run as JSON between two pages.
        $cursor = $page->next === null ? null : json_decode(json_encode($page->next, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
    } while ($cursor !== null && count($pages) < 500);

    expect(count($pages))->toBeLessThan(500);

    return $pages;
}

/**
 * The rows of every page of a kind, each with only the values it has.
 *
 * @return list<array<string, string>>
 */
function givebutterRows(ImportType $type): array
{
    return array_values(array_map(
        fn (array $row): array => array_filter($row, fn (string $value): bool => $value !== ''),
        array_merge(...array_map(fn (SourcePage $page): array => $page->rows, givebutterPages($type))),
    ));
}

/**
 * What every page of a kind left out, added up.
 *
 * @return array<string, int>
 */
function givebutterLeftOut(ImportType $type): array
{
    $counts = [];

    foreach (givebutterPages($type) as $page) {
        foreach ($page->leftOut as $what => $count) {
            $counts[$what] = ($counts[$what] ?? 0) + $count;
        }
    }

    return $counts;
}

/**
 * The rows and the counts of one transaction, with the values that decide
 * what is recorded of it.
 *
 * @param  array<string, mixed>  $values
 * @param  list<array<string, mixed>>  $items
 * @param  array<string, mixed>  $payment
 * @return array{0: list<array<string, string>>, 1: array<string, int>}
 */
function givebutterGift(array $values, array $items = [], array $payment = []): array
{
    test()->givebutter->replace('transactions', [GivebutterRecords::transaction(
        ['id' => 'tOne', 'contact_id' => 1501, 'transacted_at' => '2025-05-01T15:00:00Z', 'created_at' => '2025-05-01T15:00:00Z', ...$values],
        $items,
        $payment,
    )]);

    $rows = array_map(
        fn (array $row): array => array_intersect_key($row, array_flip(['legacy_gift_id', 'amount', 'gift_date', 'payment_method', 'fair_market_value', 'tax_deductible', 'refund_of_legacy_gift_id'])),
        givebutterRows(ImportType::Gifts),
    );

    return [$rows, givebutterLeftOut(ImportType::Gifts)];
}

beforeEach(function () {
    $this->givebutter = GivebutterRecords::install();
});

describe('what each kind becomes', function () {
    it('reads funds, without a code DonorOS cannot keep, and leaves out one that has no ID', function () {
        expect(givebutterRows(ImportType::Funds))->toBe([
            ['legacy_id' => 'f11', 'name' => 'Food Pantry', 'code' => 'PANTRY'],
            ['legacy_id' => 'f12', 'name' => 'Building Renovation'],
        ])
            ->and(givebutterLeftOut(ImportType::Funds))->toBe(['funds with no ID, which no transaction can name' => 1]);
    });

    it('reads campaigns, with the day each ends where it is held, and takes a goal of nothing for no goal', function () {
        expect(givebutterRows(ImportType::Campaigns))->toBe([
            ['legacy_id' => '21', 'name' => 'Harvest Gala 2025', 'code' => 'GALA25', 'ends_on' => '2025-09-30', 'goal' => '50000', 'active' => 'yes'],
            ['legacy_id' => '22', 'name' => 'Year-End 2024', 'code' => 'YEAR24', 'active' => 'no'],
        ]);
    });

    it('reads contacts with their households, and leaves out and counts what DonorOS could not keep', function () {
        $street = ['address_line1' => '12 Alder Court', 'address_line2' => 'Apt 3', 'city' => 'Millbrook', 'region' => 'NY', 'postal_code' => '12545', 'country' => 'US'];

        expect(givebutterRows(ImportType::Constituents))->toBe([
            [
                'legacy_id' => '1501', 'type' => 'individual', 'first_name' => 'Nora', 'last_name' => 'Vale', 'prefix' => 'Dr.', 'middle_name' => 'Jean', 'household_key' => '71',
                'email' => 'nora.vale@example.org', 'other_emails' => 'nvale@clinic.example', 'phone' => '+15550100101', ...$street,
            ],
            // Unsubscribed from mail. Not subscribed to email, which does not say that he wants none.
            ['legacy_id' => '1502', 'type' => 'individual', 'first_name' => 'Tomas', 'last_name' => 'Vale', 'household_key' => '71', 'email' => 'tomas.vale@example.org', ...$street, 'do_not_mail' => 'yes'],
            ['legacy_id' => '1503', 'type' => 'individual', 'first_name' => 'June', 'last_name' => 'Okafor', 'household_key' => '72'],
            ['legacy_id' => '1504', 'type' => 'organization', 'organization_name' => 'Quillfeather Bakery', 'phone' => '+15550100140', 'other_phones' => '+15550100141'],
        ])
            ->and(givebutterLeftOut(ImportType::Constituents))->toBe([
                'email addresses and phone numbers that are not valid' => 1,
                'addresses with no street' => 1,
                'contacts with no name' => 1,
            ]);
    });

    it('never gives an organization a household', function () {
        $this->givebutter->replace('households', [['id' => 73, 'name' => 'Bakery', 'contacts' => [['id' => 1504], ['id' => 1503]]]]);

        $rows = array_column(givebutterRows(ImportType::Constituents), null, 'legacy_id');

        expect($rows['1504'])->not->toHaveKey('household_key')
            ->and($rows['1503']['household_key'])->toBe('73');
    });

    it('reads transactions as gifts, each refund after its gift, and leaves out and counts what is no gift', function () {
        expect(givebutterRows(ImportType::Gifts))->toBe([
            // On December 31 where it was given, though it was January 1 in UTC.
            ['legacy_gift_id' => 'tNora1', 'constituent_legacy_id' => '1501', 'amount' => '100.00', 'currency' => 'USD', 'gift_date' => '2024-12-31', 'payment_method' => 'card', 'fund_legacy_id' => 'f11', 'campaign_legacy_id' => '22'],
            // A date with no time of day is not moved to the day before.
            [
                'legacy_gift_id' => 'tTomas1', 'constituent_legacy_id' => '1502', 'amount' => '250.5', 'currency' => 'USD', 'gift_date' => '2025-03-10', 'payment_method' => 'check', 'check_number' => '1042',
                'memo' => 'Handed over at the pantry.', 'fund_legacy_id' => 'f12',
            ],
            ['legacy_gift_id' => 'tNora2', 'constituent_legacy_id' => '1501', 'amount' => '75', 'currency' => 'USD', 'gift_date' => '2025-04-01', 'payment_method' => 'card', 'fund_legacy_id' => 'f11'],
            ['legacy_gift_id' => 'R-tNora2', 'constituent_legacy_id' => '1501', 'amount' => '-75', 'currency' => 'USD', 'gift_date' => '2025-04-03', 'refund_of_legacy_gift_id' => 'tNora2'],
            // What the evening was worth is known, so the ticket and the donation come in as one gift with that value.
            [
                'legacy_gift_id' => 'tJune1', 'constituent_legacy_id' => '1503', 'amount' => '150.00', 'currency' => 'USD', 'gift_date' => '2025-05-01', 'payment_method' => 'card',
                'fund_legacy_id' => 'f11', 'campaign_legacy_id' => '21', 'fair_market_value' => '40.00', 'tax_deductible' => '110.00',
            ],
            // It is not, so only the donation does.
            ['legacy_gift_id' => 'tJune2', 'constituent_legacy_id' => '1503', 'amount' => '25.00', 'currency' => 'USD', 'gift_date' => '2025-05-02', 'payment_method' => 'card', 'campaign_legacy_id' => '21'],
            [
                'legacy_gift_id' => 'tBakery1', 'constituent_legacy_id' => '1504', 'amount' => '1250', 'currency' => 'USD', 'gift_date' => '2025-05-05', 'payment_method' => 'in_kind',
                'asset_description' => 'Given in kind: Ten trays of bread.', 'memo' => 'Ten trays of bread.', 'fund_legacy_id' => 'f11',
            ],
            ['legacy_gift_id' => 'tBakery2', 'constituent_legacy_id' => '1504', 'amount' => '5000.00', 'currency' => 'USD', 'gift_date' => '2025-05-07', 'payment_method' => 'ach', 'fund_legacy_id' => 'f12'],
            ['legacy_gift_id' => 'tTomas4', 'constituent_legacy_id' => '1502', 'amount' => '40.00', 'currency' => 'USD', 'gift_date' => '2025-05-08', 'payment_method' => 'card', 'campaign_legacy_id' => '21'],
            // No contact: the check sets the row aside, and it says who gave.
            ['legacy_gift_id' => 'tGuest1', 'first_name' => 'Ida', 'last_name' => 'Marlowe', 'amount' => '20.00', 'currency' => 'USD', 'gift_date' => '2025-05-09', 'payment_method' => 'other'],
            ['legacy_gift_id' => 'tNameless1', 'constituent_legacy_id' => '1505', 'amount' => '15.00', 'currency' => 'USD', 'gift_date' => '2025-05-10', 'payment_method' => 'card'],
        ])
            ->and(givebutterLeftOut(ImportType::Gifts))->toBe([
                'fees donors covered, not added to the gift\'s amount' => 1,
                'purchases made with a donation, left out of the gift' => 1,
                'transactions that are only purchases, such as tickets' => 1,
                'transactions for nothing, such as free tickets' => 1,
                'credits to a fundraiser, whom Givebutter does not name as a contact' => 1,
                'failed payments' => 1,
                'canceled payments' => 1,
                'payments not yet received' => 1,
            ]);
    });

    it('reads the note on a contact and the activities a person logged, and counts the rest of the feed', function () {
        expect(givebutterRows(ImportType::Notes))->toBe([
            [
                'legacy_id' => 'N-1501', 'constituent_legacy_id' => '1501', 'occurred_on' => '2025-06-02', 'type' => 'note', 'subject' => 'Note on the contact in Givebutter',
                'body' => "As it stood when the contact was last changed. Givebutter does not say who wrote it, or when.\n\nPrefers to hear about the pantry.",
            ],
            ['legacy_id' => 'A-901', 'constituent_legacy_id' => '1501', 'occurred_on' => '2024-11-02', 'type' => 'note', 'subject' => 'Pantry tour', 'body' => "Written in Givebutter by Ana Ruiz.\n\nNora brought a friend."],
            ['legacy_id' => 'A-912', 'constituent_legacy_id' => '1502', 'occurred_on' => '2025-04-20', 'type' => 'note', 'subject' => 'Text message', 'body' => 'Confirmed two seats.'],
            ['legacy_id' => 'A-921', 'constituent_legacy_id' => '1504', 'occurred_on' => '2025-05-04', 'type' => 'call', 'body' => "Written in Givebutter by Ana Ruiz.\n\nBread every Friday."],
        ])
            ->and(givebutterLeftOut(ImportType::Notes))->toBe([
                'mass emails, texts, and mailings' => 1,
                'soft credits, which Givebutter does not tie to a gift' => 1,
                'entries of Givebutter\'s own log, such as a gift received or a tag added' => 1,
                'notes with no text' => 1,
            ])
            ->and(json_encode(givebutterPages(ImportType::Notes)))->not->toContain('newsletter');
    });

    it('names only fields an import reads', function (ImportType $type) {
        $keys = array_map(fn ($field): string => $field->key, app(ImportFieldCatalog::class)->fields($type));

        expect(array_diff(givebutter()->fields($type), $keys))->toBe([]);
    })->with([ImportType::Funds, ImportType::Campaigns, ImportType::Constituents, ImportType::Gifts, ImportType::Notes]);

    it('hands over only the fields it names', function (ImportType $type) {
        foreach (givebutterPages($type) as $page) {
            foreach ($page->rows as $row) {
                expect(array_diff(array_keys($row), givebutter()->fields($type)))->toBe([]);
            }
        }
    })->with([ImportType::Funds, ImportType::Campaigns, ImportType::Constituents, ImportType::Gifts, ImportType::Notes]);
});

describe('which amount is the gift', function () {
    it('takes the amount, and never adds a fee to it', function (string $amount, string $donated, string $payout) {
        [$rows, $leftOut] = givebutterGift(
            ['amount' => FakeGivebutter::number($amount), 'fee' => FakeGivebutter::number('3.20'), 'fee_covered' => FakeGivebutter::number('3.20'), 'donated' => FakeGivebutter::number($donated), 'payout' => FakeGivebutter::number($payout)],
            [GivebutterRecords::item('donation', '100.00')],
        );

        expect(array_column($rows, 'amount'))->toBe([$amount])
            ->and($leftOut)->toBe(['fees donors covered, not added to the gift\'s amount' => 1]);
    })->with([
        // The two readings of the reference: the gift is never more than the $103.20 the donor gave.
        'an amount without the covered fee' => ['100.00', '100.00', '100.00'],
        'an amount that holds the covered fee' => ['103.20', '100.00', '100.00'],
    ]);

    it('never records a tip to Givebutter', function (string $amount, array $leftOut) {
        [$rows, $counts] = givebutterGift(
            ['amount' => FakeGivebutter::number($amount)],
            [GivebutterRecords::item('donation', '100.00'), GivebutterRecords::item('tip', '12.00', 'Tip to Givebutter')],
        );

        expect(array_map(fn (array $row): string => $row['amount'], $rows))->toBe(['100.00'])
            ->and($counts)->toBe($leftOut);
    })->with([
        'an amount without the tip' => ['100.00', []],
        'an amount that holds the tip' => ['112.00', ['tips to Givebutter, left out of the gift' => 1]],
    ]);

    it('leaves out and counts a transaction whose only line is a tip', function () {
        expect(givebutterGift(['amount' => FakeGivebutter::number('12.00')], [GivebutterRecords::item('tip', '12.00')]))
            ->toBe([[], ['transactions whose items do not say how much was a donation' => 1]]);
    });

    it('records a gift in full when the organization bore the fee', function () {
        [$rows, $leftOut] = givebutterGift(['amount' => FakeGivebutter::number('100'), 'fee' => FakeGivebutter::number('3.20'), 'donated' => FakeGivebutter::number('96.80'), 'payout' => FakeGivebutter::number('96.80')]);

        expect(array_column($rows, 'amount'))->toBe(['100'])
            ->and($leftOut)->toBe([]);
    });

    it('keeps an amount to the cent, however JSON wrote it', function (string $written, string $amount) {
        expect(array_column(givebutterGift(['amount' => FakeGivebutter::number($written)])[0], 'amount'))->toBe([$amount]);
    })->with([['0.29', '0.29'], ['1.005E3', '1005'], ['4503599627370.49', '4503599627370.49']]);

    it('hands over an amount it cannot read as it stands, for the check to refuse', function () {
        expect(array_column(givebutterGift(['amount' => FakeGivebutter::number('10.005')], [GivebutterRecords::item('ticket', '10.00')])[0], 'amount'))->toBe(['10.005']);
    });

    it('keeps the value of what the donor received, and what is deductible, only as Givebutter gives them', function (array $values, array $items, ?array $expected, array $leftOut) {
        [$rows, $counts] = givebutterGift(['amount' => FakeGivebutter::number('150.00'), ...$values], array_map(fn (array $item): array => GivebutterRecords::item(...$item), $items));

        expect($rows === [] ? null : [$rows[0]['amount'], $rows[0]['fair_market_value'] ?? null, $rows[0]['tax_deductible'] ?? null])->toBe($expected)
            ->and($counts)->toBe($leftOut);
    })->with([
        'a donation, with neither' => [[], [['donation', '150.00']], ['150.00', null, null], []],
        'a donation with a thank-you gift' => [['fair_market_value_amount' => '20.00', 'tax_deductible_amount' => '130.00'], [['donation', '150.00']], ['150.00', '20.00', '130.00'], []],
        'a donation that is not deductible' => [['tax_deductible_amount' => '0.00'], [['donation', '150.00']], ['150.00', null, '0.00'], []],
        'more received than given' => [['fair_market_value_amount' => '200.00'], [['donation', '150.00']], ['150.00', '150.00', null], []],
        'a ticket worth less than its price' => [['fair_market_value_amount' => '40.00'], [['ticket', '150.00']], ['150.00', '40.00', null], []],
        'a ticket worth its price' => [['fair_market_value_amount' => '150.00'], [['ticket', '150.00']], null, ['transactions that are only purchases, such as tickets' => 1]],
        // A value of nothing for a ticket is taken for one nobody set.
        'a ticket worth nothing' => [['fair_market_value_amount' => '0.00', 'tax_deductible_amount' => '150.00'], [['ticket', '150.00']], null, ['transactions that are only purchases, such as tickets' => 1]],
        'an auction item and a donation' => [['tax_deductible_amount' => '150.00'], [['auction', '120.00'], ['donation', '30.00']], ['30.00', null, null], ['purchases made with a donation, left out of the gift' => 1]],
        'a ticket, a donation, and the fee of both' => [[], [['ticket', '100.00'], ['donation', '45.00'], ['fee', '5.00']], ['45.00', null, null], ['purchases made with a donation, left out of the gift' => 1]],
        'a free ticket and a donation' => [[], [['ticket', '0'], ['donation', '150.00']], ['150.00', null, null], []],
        'items that come to more than was paid' => [[], [['ticket', '50.00'], ['donation', '175.00']], null, ['transactions whose items do not say how much was a donation' => 1]],
        'no items at all' => [[], [], ['150.00', null, null], []],
    ]);

    it('does not take the value of goods that were given for a benefit to their donor', function () {
        [$rows] = givebutterGift(['amount' => FakeGivebutter::number('800.00'), 'method' => 'property', 'fair_market_value_amount' => '800.00'], [GivebutterRecords::item('donation', '800.00')]);

        expect($rows[0]['fair_market_value'] ?? null)->toBeNull();
    });
});

describe('how a transaction was paid, and whether it was', function () {
    it('knows every payment method the reference lists', function (string $method, string $expected, ?string $asset) {
        $this->givebutter->replace('transactions', [GivebutterRecords::transaction([
            'id' => 'tOne', 'contact_id' => 1501, 'amount' => FakeGivebutter::number('10.00'), 'method' => $method, 'transacted_at' => '2025-05-01T15:00:00Z', 'created_at' => '2025-05-01T15:00:00Z',
        ])]);

        $row = givebutterRows(ImportType::Gifts)[0];

        expect([$row['payment_method'], $row['asset_description'] ?? null])->toBe([$expected, $asset]);
    })->with([
        ['ach', 'ach', null], ['card', 'card', null], ['cash', 'cash', null], ['check', 'check', null], ['digital_wallet', 'card', null], ['donor_advised_fund', 'daf', null],
        ['paypal', 'other', null], ['venmo', 'other', null], ['cashapp', 'other', null], ['terminal', 'card', null], ['stock', 'stock', 'Stock'], ['in-kind', 'in_kind', 'Given in kind'],
        ['property', 'in_kind', 'Property'], ['other', 'other', null], ['none', 'other', null],
    ]);

    it('keeps a check number that is too long with the memo', function () {
        $long = str_repeat('Check 1042, ', 4);
        $this->givebutter->replace('transactions', [GivebutterRecords::transaction([
            'id' => 'tOne', 'contact_id' => 1501, 'amount' => FakeGivebutter::number('10.00'), 'method' => 'check', 'check_number' => $long, 'internal_note' => 'By post.',
            'transacted_at' => '2025-05-01T15:00:00Z', 'created_at' => '2025-05-01T15:00:00Z',
        ])]);

        $row = givebutterRows(ImportType::Gifts)[0];

        expect($row)->not->toHaveKey('check_number')
            ->and($row['memo'])->toBe("By post.\n\nCheck number: ".trim($long));
    });

    it('leaves out a status it does not know, and counts it', function () {
        expect(givebutterGift(['amount' => FakeGivebutter::number('10.00'), 'status' => 'disputed']))
            ->toBe([[], ['transactions with a status this source does not know' => 1]]);
    });

    it('records a refund in full, whichever way Givebutter says there was one', function (string $status, array $payment) {
        [$rows] = givebutterGift(['amount' => FakeGivebutter::number('10.00'), 'status' => $status], [], $payment);

        expect(array_column($rows, 'amount', 'legacy_gift_id'))->toBe(['tOne' => '10.00', 'R-tOne' => '-10.00'])
            ->and($rows[1]['refund_of_legacy_gift_id'])->toBe('tOne');
    })->with([
        'as a yes' => ['succeeded', ['refunded' => true, 'refunded_at' => '2025-05-04T15:00:00Z']],
        'as text' => ['succeeded', ['refunded' => 'true', 'refunded_at' => '2025-05-04T15:00:00Z']],
        'by its date' => ['succeeded', ['refunded_at' => '2025-05-04T15:00:00Z']],
        'with a status of its own' => ['refunded', ['refunded' => true, 'refunded_at' => '2025-05-04T15:00:00Z']],
    ]);

    it('refunds only the donation, when only the donation came in', function () {
        [$rows] = givebutterGift(['amount' => FakeGivebutter::number('125.00')], [GivebutterRecords::item('ticket', '100.00'), GivebutterRecords::item('donation', '25.00')], ['refunded' => true, 'refunded_at' => '2025-05-04']);

        expect(array_column($rows, 'amount'))->toBe(['25.00', '-25.00']);
    });

    it('never guesses at a refund: one with no date, or of part of the payments, is set aside', function () {
        [$undated] = givebutterGift(['amount' => FakeGivebutter::number('10.00')], [], ['refunded' => true]);
        expect($undated[1])->toMatchArray(['amount' => '-10.00'])->not->toHaveKey('gift_date');

        $transaction = GivebutterRecords::transaction(['id' => 'tOne', 'contact_id' => 1501, 'amount' => FakeGivebutter::number('10.00'), 'transacted_at' => '2025-05-01', 'created_at' => '2025-05-01T15:00:00Z']);
        $payment = $transaction['transactions'][0];
        $transaction['transactions'] = [$payment, [...$payment, 'refunded' => true, 'refunded_at' => '2025-05-04']];
        $this->givebutter->replace('transactions', [$transaction]);

        expect(givebutterRows(ImportType::Gifts)[1])->toBe(['legacy_gift_id' => 'R-tOne', 'constituent_legacy_id' => '1501', 'currency' => 'USD', 'gift_date' => '2025-05-04', 'refund_of_legacy_gift_id' => 'tOne']);
    });

    it('never dates a refund before its gift', function () {
        // A gift with a date alone, refunded in the first hours of that day in UTC.
        [$rows] = givebutterGift(['amount' => FakeGivebutter::number('10.00'), 'transacted_at' => '2025-03-10T00:00:00Z', 'timezone' => 'America/New_York'], [], ['refunded' => true, 'refunded_at' => '2025-03-10T02:00:00Z']);

        expect(array_column($rows, 'gift_date'))->toBe(['2025-03-10', '2025-03-10']);
    });
});

describe('the day something happened', function () {
    it('is the day it was where it happened', function (string $value, string $timezone, string $day) {
        expect((new Record(['at' => $value]))->day('at', $timezone))->toBe($day);
    })->with([
        'an evening that was the next day in UTC' => ['2025-01-01T02:30:00Z', 'America/New_York', '2024-12-31'],
        'a morning that was the day before in UTC' => ['2025-01-01T20:30:00.000000Z', 'Pacific/Auckland', '2025-01-02'],
        'a date with no time of day' => ['2025-01-01T00:00:00Z', 'America/New_York', '2025-01-01'],
        'a date alone' => ['2025-01-01', 'America/New_York', '2025-01-01'],
        'no time zone' => ['2025-01-01T02:30:00Z', '', '2025-01-01'],
        'a time zone that is none' => ['2025-01-01T02:30:00Z', 'Millbrook', '2025-01-01'],
        'a moment that says where it was' => ['2024-12-31T21:30:00-05:00', '', '2024-12-31'],
        'no moment at all' => ['last spring', 'America/New_York', ''],
    ]);
});

describe('reading a page at a time', function () {
    beforeEach(fn () => config(['donoros-givebutter.page_size' => 2]));

    it('asks for contacts and transactions in the order they were created, and for every other list as it comes', function () {
        foreach (givebutter()->recordTypes() as $type) {
            givebutterPages($type);
        }

        $asked = [];

        foreach ($this->givebutter->queries as [$path, $query]) {
            $asked[$path] ??= $query;
        }

        expect($asked)->toBe([
            '/v1/funds' => ['page' => '1', 'per_page' => '2'],
            '/v1/campaigns' => ['page' => '1', 'per_page' => '2'],
            '/v1/households' => ['page' => '1', 'per_page' => '2'],
            '/v1/contacts' => ['sortBy' => 'created_at', 'page' => '1', 'per_page' => '2'],
            '/v1/transactions' => ['sortBy' => 'created_at', 'page' => '1', 'per_page' => '2'],
            '/v1/contacts/{contact}/activities' => ['page' => '1', 'per_page' => '2'],
        ]);
    });

    it('reads every page of a list, and says how many records there are', function () {
        $pages = givebutterPages(ImportType::Gifts);

        expect(array_map(fn (SourcePage $page): array => array_column($page->rows, 'legacy_gift_id'), $pages))->toBe([
            ['tNora1', 'tTomas1'], ['tNora2', 'R-tNora2', 'tJune1'], ['tJune2'], ['tBakery1'], ['tBakery2', 'tTomas4'], ['tGuest1', 'tNameless1'], [], [],
        ])
            ->and(array_unique(array_column($pages, 'total')))->toBe([15]);
    });

    it('reads the same records whatever the size of a page', function (int $size, int $requests) {
        $rows = [];

        foreach (givebutter()->recordTypes() as $type) {
            $rows[$type->value] = givebutterRows($type);
        }

        config(['donoros-givebutter.page_size' => $size, 'donoros-givebutter.requests_per_step' => $requests]);

        foreach (givebutter()->recordTypes() as $type) {
            expect(givebutterRows($type))->toBe($rows[$type->value]);
        }
    })->with([[1, 1], [3, 2], [100, 15]]);

    it('passes over a transaction it has read once already', function () {
        $this->givebutter->whileRead = function (FakeGivebutter $givebutter, string $list, int $page): void {
            if ($list === 'transactions' && $page === 2) {
                // A transaction created at the very start moves the rest along by one.
                $givebutter->with('transactions', [[...GivebutterRecords::transactions()[1], 'id' => 'tEarlier', 'created_at' => '2024-01-01T00:00:00Z']]);
            }
        };

        $ids = array_column(givebutterRows(ImportType::Gifts), 'legacy_gift_id');

        expect($ids)->toBe(array_values(array_unique($ids)))
            ->and($ids)->toHaveCount(11);
    });

    it('reads every record of a list that grows at the front, and none twice', function () {
        config(['donoros-givebutter.requests_per_step' => 1]);
        $this->givebutter->whileRead = function (FakeGivebutter $givebutter, string $list, int $page): void {
            if ($list === 'activities' && $page === 2) {
                $givebutter->whileRead = null;
                $givebutter->atTheFront('activities:1501', GivebutterRecords::activity(['id' => 905, 'type' => 'note', 'data' => 'Added while it was read.', 'occurred_at' => '2025-06-01T09:00:00Z']));
            }
        };

        $counts = givebutterLeftOut(ImportType::Notes);

        // The entry that came again on the second page is counted once.
        expect($counts['soft credits, which Givebutter does not tie to a gift'])->toBe(1)
            ->and($counts['entries of Givebutter\'s own log, such as a gift received or a tag added'])->toBe(1);
    });

    it('reads a kind again from the start when a record was deleted from a page already read', function (ImportType $type, string $list, string|int $id, string $message) {
        $this->givebutter->whileRead = function (FakeGivebutter $givebutter, string $read, int $page) use ($list, $id): void {
            if ($read === $list && $page === 2) {
                $givebutter->delete($list, $id);
            }
        };

        expect(fn () => givebutterPages($type))->toThrow(ImportSourceChangedException::class, $message);
    })->with([
        'transactions' => [ImportType::Gifts, 'transactions', 'tNora1', 'Givebutter said it held 15 transactions, and then 14, so records were deleted from Givebutter while they were read.'],
        'contacts' => [ImportType::Constituents, 'contacts', 1501, 'Givebutter said it held 5 contacts, and then 4, so records were deleted from Givebutter while they were read.'],
        'contacts, for their notes' => [ImportType::Notes, 'contacts', 1501, 'Givebutter said it held 5 contacts, and then 4'],
        'funds' => [ImportType::Funds, 'funds', 'f11', 'Givebutter said it held 3 funds, and then 2'],
    ]);

    it('reads a kind again when fewer records were read than Givebutter said it held', function () {
        $this->givebutter->whileRead = function (FakeGivebutter $givebutter, string $list, int $page): void {
            if ($list === 'funds' && $page === 2) {
                // Givebutter now gives the funds in another order.
                $givebutter->replace('funds', [GivebutterRecords::funds()[1], GivebutterRecords::funds()[2], GivebutterRecords::funds()[0]]);
            }
        };

        expect(fn () => givebutterPages(ImportType::Funds))->toThrow(
            ImportSourceChangedException::class,
            'Givebutter said it held 3 funds when reading began, and 2 were read, so records changed in Givebutter while they were read.',
        );
    });

    it('stops when Givebutter gives a page out of the order it was asked for', function () {
        $records = [new Record(['id' => '3', 'created_at' => '2025-04-12T15:00:01Z']), new Record(['id' => '4', 'created_at' => '2025-04-12T15:00:00.999Z'])];

        expect(fn () => (new ReadPosition(ReadPosition::BY_CREATED))->advance($records, 2, 'transactions'))
            ->toThrow(RuntimeException::class, 'Givebutter did not give its transactions in the order asked for');
    });

    it('stops when a record does not say what it is or when it was created', function (array $record, string $message) {
        expect(fn () => (new ReadPosition(ReadPosition::BY_CREATED))->advance([new Record($record)], 1, 'contacts'))->toThrow(RuntimeException::class, $message);
    })->with([
        'no ID' => [['id' => null, 'created_at' => '2025-04-12T15:00:00Z'], 'Givebutter gave one of its contacts without an ID.'],
        'no time' => [['id' => '3', 'created_at' => 'soon'], 'Givebutter gave one of its contacts without the time it was created, so DonorOS cannot read them in order.'],
    ]);

    it('stops with the reason when more records were created at one moment than a cursor can remember', function () {
        $position = new ReadPosition(ReadPosition::BY_CREATED, last: '2025-04-12T15:00:00.000000', ids: array_map(strval(...), range(1, ReadPosition::MOST_REMEMBERED)));

        expect(fn () => $position->advance([new Record(['id' => '99999', 'created_at' => '2025-04-12T15:00:00Z'])], 10_000, 'transactions'))
            ->toThrow(ImportSourceUnavailableException::class, 'More than 5,000 transactions were created in Givebutter at the same moment, more than DonorOS can read in order.');
    });

    it('keeps no name and no contact detail in a cursor', function () {
        $cursors = json_encode(array_map(
            fn (ImportType $type): array => array_map(fn (SourcePage $page): ?array => $page->next, givebutterPages($type)),
            givebutter()->recordTypes(),
        ), JSON_THROW_ON_ERROR);

        expect($cursors)->not->toContain('Vale')
            ->and($cursors)->not->toContain('@')
            ->and($cursors)->not->toContain(FakeGivebutter::API_KEY);
    });
});

describe('who is in each household', function () {
    it('is read from the households before the contacts, and asks nothing about a contact', function () {
        givebutterPages(ImportType::Constituents);

        // The reference gives the households with no sign of where they end, so a page with nothing on it ends them.
        expect($this->givebutter->sent)->toBe(['GET /v1/households', 'GET /v1/households', 'GET /v1/contacts']);
    });

    it('is the same when the households come with their total', function () {
        $rows = givebutterRows(ImportType::Constituents);
        $this->givebutter->wrapHouseholds();
        $this->givebutter->sent = [];

        expect(givebutterRows(ImportType::Constituents))->toBe($rows)
            ->and($this->givebutter->sent)->toBe(['GET /v1/households', 'GET /v1/contacts']);
    });

    it('is asked of each household when they come without their contacts', function () {
        config(['donoros-givebutter.requests_per_step' => 1]);
        $rows = givebutterRows(ImportType::Constituents);
        $this->givebutter->householdsWithoutContacts();
        $this->givebutter->sent = [];

        expect(givebutterRows(ImportType::Constituents))->toBe($rows)
            ->and(array_count_values($this->givebutter->sent)['GET /v1/households/{household}/contacts'])->toBe(2);
    });

    it('is no one, for a household that is gone', function () {
        $this->givebutter->householdsWithoutContacts()->refuse('/v1/households/72/contacts', 404);
        $rows = array_column(givebutterRows(ImportType::Constituents), 'household_key', 'legacy_id');

        expect($rows)->toBe(['1501' => '71', '1502' => '71']);
    });

    it('waits for a person when the key may not read it', function () {
        $this->givebutter->householdsWithoutContacts()->refuse('/v1/households/71/contacts', 403);

        expect(fn () => givebutterPages(ImportType::Constituents))->toThrow(ImportSourceUnavailableException::class, 'Check what the key in EXT_GIVEBUTTER_API_KEY is allowed to do');
    });

    it('is asked once of households that come all at once, whatever the size of a page', function () {
        config(['donoros-givebutter.page_size' => 1]);
        $rows = givebutterRows(ImportType::Constituents);
        $this->givebutter->householdsAllAtOnce();
        $this->givebutter->sent = [];

        expect(givebutterRows(ImportType::Constituents))->toBe($rows)
            ->and(array_count_values($this->givebutter->sent)['GET /v1/households'])->toBe(1);
    });

    it('is read again when the cache let it go, and the contacts carry on from where they stood', function () {
        config(['donoros-givebutter.page_size' => 2]);
        $cursor = null;
        $rows = [];
        $flushed = false;

        do {
            $page = givebutter()->page(ImportType::Constituents, $cursor);
            $rows = [...$rows, ...array_column($page->rows, 'legacy_id')];
            $cursor = $page->next;

            if ($rows !== [] && ! $flushed) {
                app(Repository::class)->clear();
                $flushed = true;
            }
        } while ($cursor !== null);

        expect($rows)->toBe(['1501', '1502', '1503', '1504'])
            ->and(array_count_values($this->givebutter->sent)['GET /v1/households'])->toBe(4);
    });
});

describe('when a contact\'s activities are not given', function () {
    it('counts an archived contact, or one that is gone, and carries on', function (string $path, int $status) {
        $this->givebutter->refuse($path, $status);

        expect(givebutterLeftOut(ImportType::Notes))->toHaveKey('contacts whose activities Givebutter did not give', 1)
            ->and(array_column(givebutterRows(ImportType::Notes), 'legacy_id'))->toContain('A-921');
    })->with([
        'archived' => ['/v1/contacts/1503/activities', 403],
        'gone' => ['/v1/contacts/1502/activities', 404],
    ]);

    it('waits for a person when the key may not read them', function () {
        $this->givebutter->refuse('/v1/contacts/1501/activities', 403);

        expect(fn () => givebutterPages(ImportType::Notes))->toThrow(ImportSourceUnavailableException::class, 'Givebutter does not let the API key read everything a migration reads.');
    });
});

describe('when Givebutter cannot be read', function () {
    it('waits as long as Givebutter asks when it has taken too many requests', function (array $headers, int $wait, string $message) {
        $this->givebutter->failNext(429, $headers);

        try {
            givebutter()->page(ImportType::Funds, null);
            $this->fail('A request Givebutter refused was taken for an answer.');
        } catch (ImportSourceUnavailableException $exception) {
            expect($exception->retryAfterSeconds)->toBe($wait)
                ->and($exception->getMessage())->toBe($message);
        }
    })->with([
        'for the seconds it says' => [['Retry-After' => '90'], 90, 'Givebutter has taken as many requests as it allows for now. Reading carries on in about 2 minutes.'],
        'a minute when it does not say' => [[], 60, 'Givebutter has taken as many requests as it allows for now. Reading carries on in about 1 minute.'],
        'no longer than DonorOS waits on its own' => [['Retry-After' => '7200'], 900, 'Givebutter has taken as many requests as it allows for now. Reading carries on in about 120 minutes.'],
    ]);

    it('asks again in a minute when Givebutter cannot be reached or fails', function (Closure $fail) {
        $fail($this->givebutter);

        try {
            givebutter()->page(ImportType::Funds, null);
            $this->fail('A failed request was taken for an answer.');
        } catch (ImportSourceUnavailableException $exception) {
            expect($exception->retryAfterSeconds)->toBe(60);
        }
    })->with([
        'no connection' => [fn (FakeGivebutter $givebutter) => $givebutter->dropNext()],
        'an error of its own' => [fn (FakeGivebutter $givebutter) => $givebutter->failNext(503)],
    ]);

    it('says what to check when a key is refused, and waits for a person', function (Closure $refuse, string $message) {
        $refuse($this->givebutter);

        try {
            givebutter()->page(ImportType::Funds, null);
            $this->fail('A refused key was taken for an answer.');
        } catch (ImportSourceUnavailableException $exception) {
            expect($exception->getMessage())->toBe($message)
                ->and($exception->retryAfterSeconds)->toBeNull();
        }
    })->with([
        'a key that is wrong' => [fn (FakeGivebutter $givebutter) => $givebutter->refuseKey(), 'Givebutter refused the API key. Check EXT_GIVEBUTTER_API_KEY, and carry on.'],
        'a key that may not read' => [
            fn (FakeGivebutter $givebutter) => $givebutter->refuse('/v1/funds', 403),
            'Givebutter does not let the API key read everything a migration reads. Check what the key in EXT_GIVEBUTTER_API_KEY is allowed to do, and carry on.',
        ],
    ]);

    it('never repeats what Givebutter answered', function (int $status, string $body, string $message) {
        $this->givebutter->failNext($status, [], $body);

        try {
            givebutter()->page(ImportType::Funds, null);
            $this->fail('An answer that could not be used was taken for records.');
        } catch (RuntimeException $exception) {
            expect($exception->getMessage())->toBe($message)
                ->and($exception->getPrevious())->toBeNull();
        }
    })->with([
        'a refused request' => [422, '{"message":"The given data was invalid for Nora Vale, nora.vale@example.org"}', 'Givebutter refused [GET /v1/funds] with status 422.'],
        'another address' => [302, '', 'Givebutter refused [GET /v1/funds] with status 302.'],
        'not JSON' => [200, '<html>Nora Vale</html>', 'Givebutter answered [GET /v1/funds] with something other than the records it was asked for.'],
        'no records' => [200, '{"message":"Nora Vale"}', 'Givebutter answered [GET /v1/funds] with something other than the records it was asked for.'],
        'records with no wrapper, where the reference gives one' => [200, '[{"id":"f11","name":"Nora Vale"}]', 'Givebutter answered [GET /v1/funds] with something other than the records it was asked for.'],
    ]);

    it('is not connected without a key, and says what to set', function () {
        config(['donoros-givebutter.api_key' => ' ']);

        expect(givebutter()->isConnected())->toBeFalse()
            ->and(givebutter()->connectionSettings()->variables)->toBe(['EXT_GIVEBUTTER_API_KEY'])
            ->and(fn () => givebutter()->page(ImportType::Funds, null))->toThrow(ImportSourceUnavailableException::class, 'Givebutter is not connected. Set EXT_GIVEBUTTER_API_KEY, and carry on.')
            ->and($this->givebutter->sent)->toBe([]);
    });

    it('reads from the address it is given', function () {
        config(['donoros-givebutter.api_url' => 'https://api.givebutter.example/']);

        expect(fn () => givebutter()->page(ImportType::Funds, null))->toThrow(StrayRequestException::class, 'https://api.givebutter.example/v1/funds');
    });
});

describe('testing the connection', function () {
    it('tells the account by how many campaigns it has', function () {
        expect(givebutter()->testConnection())->toEqual(new ConnectionCheck(true, 'Connected to Givebutter, to an account with 2 campaigns.'))
            ->and($this->givebutter->queries)->toBe([['/v1/campaigns', ['page' => '1', 'per_page' => '1']]]);
    });

    it('never throws, whatever Givebutter answers', function (Closure $fail, string $message) {
        $fail($this->givebutter);

        expect(givebutter()->testConnection())->toEqual(new ConnectionCheck(false, $message));
    })->with([
        'a refused key' => [fn (FakeGivebutter $givebutter) => $givebutter->refuseKey(), 'Givebutter refused the API key. Check EXT_GIVEBUTTER_API_KEY, and carry on.'],
        'no connection' => [fn (FakeGivebutter $givebutter) => $givebutter->dropNext(), 'Givebutter could not be reached. DonorOS asks again in a minute.'],
        'an answer that is not JSON' => [fn (FakeGivebutter $givebutter) => $givebutter->failNext(200, [], '<html></html>'), 'Givebutter answered in a way DonorOS did not expect. Check EXT_GIVEBUTTER_API_URL.'],
        'an address with nothing there' => [fn (FakeGivebutter $givebutter) => $givebutter->failNext(404), 'Givebutter answered in a way DonorOS did not expect. Check EXT_GIVEBUTTER_API_URL.'],
    ]);
});

describe('only reading', function () {
    it('makes no request but those that read', function () {
        $this->givebutter->householdsWithoutContacts();

        foreach (givebutter()->recordTypes() as $type) {
            givebutterPages($type);
        }

        givebutter()->testConnection();

        expect(array_values(array_unique($this->givebutter->sent)))->toEqualCanonicalizing(GivebutterApi::READS);
    });

    it('refuses any other request before it is sent', function (string $method, string $path) {
        expect(fn () => GivebutterApi::mustRead($method, $path))->toThrow(LogicException::class, 'This source only reads.');
    })->with([
        'recording a transaction' => ['POST', '/v1/transactions'],
        'changing a contact' => ['PATCH', '/v1/contacts/{contact}'],
        'taking a contact out of a household' => ['DELETE', '/v1/households/{household}/contacts/{contact}'],
        'logging an activity' => ['POST', '/v1/contacts/{contact}/activities'],
        'reading what it does not read' => ['GET', '/v1/payouts'],
    ]);

    it('asks about nothing but an ID', function (?string $of) {
        expect(fn () => app(GivebutterApi::class)->list('/v1/contacts/{contact}/activities', 1, 1, of: $of))->toThrow(LogicException::class)
            ->and($this->givebutter->sent)->toBe([]);
    })->with([null, '..', '1501/tags', '']);

    it('hands over no detail of a card', function () {
        expect(json_encode(givebutterPages(ImportType::Gifts)))->not->toContain('4242')->not->toContain('Visa');
    });
});
