<?php

declare(strict_types=1);

use App\Contracts\Imports\Data\SourcePage;
use App\Contracts\Payments\Data\ConnectionCheck;
use App\Enums\ImportType;
use App\Exceptions\ImportSourceChangedException;
use App\Exceptions\ImportSourceUnavailableException;
use App\Services\Imports\ImportFieldCatalog;
use App\Services\Imports\ImportSourceManager;
use DonorOS\Bloomerang\Api\BloomerangApi;
use DonorOS\Bloomerang\BloomerangSource;
use DonorOS\Bloomerang\Mapping\Record;
use DonorOS\Bloomerang\Reading\ReadPosition;
use DonorOS\Bloomerang\Testing\BloomerangRecords;
use DonorOS\Bloomerang\Testing\FakeBloomerang;
use Illuminate\Http\Client\StrayRequestException;

/*
 * Bloomerang as a source: what each kind of record becomes, how each list
 * is read a page at a time, and what happens when Bloomerang cannot be
 * read, or its records change while they are read. Bloomerang is never
 * reached: FakeBloomerang answers as its published reference says it does.
 */

function bloomerang(): BloomerangSource
{
    $source = app(ImportSourceManager::class)->find(BloomerangSource::KEY);

    expect($source)->toBeInstanceOf(BloomerangSource::class);

    return $source;
}

/**
 * Every page of a kind, read to the end.
 *
 * @return list<SourcePage>
 */
function bloomerangPages(ImportType $type): array
{
    $pages = [];
    $cursor = null;

    do {
        $page = bloomerang()->page($type, $cursor);
        $pages[] = $page;
        $cursor = $page->next;
    } while ($cursor !== null && count($pages) < 500);

    return $pages;
}

/**
 * The rows of every page of a kind, each with only the values it has.
 *
 * @return list<array<string, string>>
 */
function bloomerangRows(ImportType $type): array
{
    return array_values(array_map(
        fn (array $row): array => array_filter($row, fn (string $value): bool => $value !== ''),
        array_merge(...array_map(fn (SourcePage $page): array => $page->rows, bloomerangPages($type))),
    ));
}

/**
 * What every page of a kind left out, added up.
 *
 * @return array<string, int>
 */
function bloomerangLeftOut(ImportType $type): array
{
    $counts = [];

    foreach (bloomerangPages($type) as $page) {
        foreach ($page->leftOut as $what => $count) {
            $counts[$what] = ($counts[$what] ?? 0) + $count;
        }
    }

    return $counts;
}

beforeEach(function () {
    $this->bloomerang = BloomerangRecords::install();
});

describe('what each kind becomes', function () {
    it('reads funds in Bloomerang\'s own order', function () {
        expect(bloomerangRows(ImportType::Funds))->toBe([
            ['legacy_id' => '102', 'name' => 'Food Pantry', 'active' => 'yes'],
            ['legacy_id' => '101', 'name' => 'Building Renovation', 'active' => 'yes'],
            ['legacy_id' => '103', 'name' => 'Holiday Meals 2019', 'active' => 'no'],
        ]);
    });

    it('reads campaigns, and takes a goal of nothing for no goal', function () {
        expect(bloomerangRows(ImportType::Campaigns))->toBe([
            ['legacy_id' => '201', 'name' => 'Spring Appeal 2025', 'starts_on' => '2025-04-01', 'ends_on' => '2025-06-30', 'goal' => '50000.00', 'active' => 'yes'],
            ['legacy_id' => '202', 'name' => 'Year-End 2024', 'starts_on' => '2024-11-01', 'ends_on' => '2024-12-31', 'active' => 'no'],
        ]);
    });

    it('reads constituents with their households, preferences, and every email address and phone number that is not bad', function () {
        expect(bloomerangRows(ImportType::Constituents))->toBe([
            [
                'legacy_id' => '1001', 'type' => 'individual', 'prefix' => 'Mr.', 'first_name' => 'Marcus', 'middle_name' => 'David', 'last_name' => 'Castellano', 'household_key' => '5001', 'household_role' => 'primary',
                'email' => 'mcastellano@work.example', 'other_emails' => 'marcus.castellano@example.org', 'phone' => '(555) 012-3401',
                'address_line1' => '219 Oak Hill Drive', 'address_line2' => 'Unit 2', 'city' => 'Springfield', 'region' => 'OR', 'postal_code' => '97478', 'country' => 'United States',
                'do_not_call' => 'yes',
            ],
            [
                'legacy_id' => '1002', 'type' => 'individual', 'prefix' => 'Mrs.', 'first_name' => 'Elena', 'last_name' => 'Castellano', 'household_key' => '5001',
                // A fax number is not a phone to call.
                'email' => 'elena.castellano@example.org', 'phone' => '(555) 012-3400',
                'address_line1' => '219 Oak Hill Drive', 'address_line2' => 'Unit 2', 'city' => 'Springfield', 'region' => 'OR', 'postal_code' => '97478', 'country' => 'United States',
                'do_not_email' => 'yes',
            ],
            [
                'legacy_id' => '1003', 'type' => 'organization', 'organization_name' => 'Riverbend Community Foundation',
                'address_line1' => '1 Riverbend Plaza', 'address_line2' => 'Suite 400', 'city' => 'Eugene', 'region' => 'OR', 'postal_code' => '97401', 'country' => 'United States',
            ],
            // A bad address is not brought over.
            ['legacy_id' => '1004', 'type' => 'individual', 'first_name' => 'June', 'last_name' => 'Okafor', 'do_not_mail' => 'yes', 'deceased' => 'yes'],
            ['legacy_id' => '1005', 'type' => 'individual', 'first_name' => 'Priya', 'last_name' => 'Natarajan', 'email' => 'priya@riverbend.example'],
        ])
            // Only those with more than the primary one are looked up.
            ->and(array_values(array_filter($this->bloomerang->queries, fn (array $query): bool => in_array($query[0], ['emails', 'phones'], true))))->toBe([
                ['emails', ['constituent' => '1001', 'skip' => '0', 'take' => '50']],
                ['phones', ['constituent' => '1002', 'skip' => '0', 'take' => '50']],
            ]);
    });

    it('reads a transaction as a row for each designation of money given, its refunds after it, and its soft credits', function () {
        expect(bloomerangRows(ImportType::Gifts))->toBe([
            [
                'legacy_gift_id' => '3001', 'constituent_legacy_id' => '1001', 'gift_date' => '2025-04-12', 'payment_method' => 'check', 'check_number' => '1042', 'acknowledged' => 'yes',
                'amount' => '1000.00', 'fund_legacy_id' => '101', 'campaign_legacy_id' => '201', 'memo' => 'Renovation gift', 'soft_credit_legacy_id' => '1002', 'soft_credit_amount' => '1000.00',
            ],
            ['legacy_gift_id' => '3002', 'constituent_legacy_id' => '1001', 'gift_date' => '2024-12-30', 'payment_method' => 'card', 'amount' => '150.10', 'fund_legacy_id' => '101', 'campaign_legacy_id' => '202'],
            // A soft credit to the donor is passed over, and the first of the others kept.
            [
                'legacy_gift_id' => '3002', 'constituent_legacy_id' => '1001', 'gift_date' => '2024-12-30', 'payment_method' => 'card', 'amount' => '99.90', 'fund_legacy_id' => '102', 'campaign_legacy_id' => '202',
                'soft_credit_legacy_id' => '1005', 'soft_credit_amount' => '50.00',
            ],
            // What Bloomerang holds is not deductible is the value of what the donor received.
            ['legacy_gift_id' => '3003', 'constituent_legacy_id' => '1002', 'gift_date' => '2025-01-15', 'payment_method' => 'cash', 'amount' => '75.5', 'fund_legacy_id' => '102', 'fair_market_value' => '25.00'],
            ['legacy_gift_id' => 'R-8001', 'constituent_legacy_id' => '1002', 'amount' => '-75.50', 'gift_date' => '2025-01-20', 'memo' => 'Returned', 'refund_of_legacy_gift_id' => '3003'],
            ['legacy_gift_id' => '3004', 'constituent_legacy_id' => '1003', 'gift_date' => '2025-02-01', 'payment_method' => 'ach', 'amount' => '5000', 'fund_legacy_id' => '102'],
            // A gift the organization chose not to acknowledge is never receipted.
            [
                'legacy_gift_id' => '3005', 'constituent_legacy_id' => '1003', 'gift_date' => '2025-03-03', 'payment_method' => 'in_kind', 'asset_description' => 'Ten cases of canned goods',
                'acknowledged' => 'yes', 'amount' => '1250', 'fund_legacy_id' => '101',
            ],
            ['legacy_gift_id' => '3007', 'constituent_legacy_id' => '1005', 'gift_date' => '2025-06-01', 'payment_method' => 'other', 'amount' => '25.00', 'fund_legacy_id' => '101'],
        ])
            ->and(bloomerangLeftOut(ImportType::Gifts))->toBe([
                "soft credits to the gift's own donor" => 1,
                'soft credits beyond the first on a designation' => 1,
                'pledges and recurring gift schedules' => 2,
            ]);
    });

    it('reads notes and then interactions, with who wrote each, and leaves out mass emails and notes with no text', function () {
        expect(bloomerangRows(ImportType::Notes))->toBe([
            ['legacy_id' => 'N-9001', 'constituent_legacy_id' => '1001', 'occurred_on' => '2025-10-05', 'type' => 'note', 'body' => "Written in Bloomerang by Development Team.\n\nThanked Marcus for the renovation gift."],
            [
                'legacy_id' => 'I-9501', 'constituent_legacy_id' => '1003', 'occurred_on' => '2025-11-02', 'type' => 'meeting', 'subject' => 'Pantry tour',
                'body' => "Written in Bloomerang by Ana Ruiz.\nPurpose: Impact cultivation.\n\nToured the pantry with Priya.",
            ],
            ['legacy_id' => 'I-9503', 'constituent_legacy_id' => '1002', 'occurred_on' => '2025-11-20', 'type' => 'note', 'subject' => 'Text message', 'body' => "Written in Bloomerang by Ana Ruiz.\n\nConfirmed two seats at the gala."],
        ])
            ->and(bloomerangLeftOut(ImportType::Notes))->toBe(['notes with no text' => 1, 'mass emails' => 1])
            ->and(json_encode(bloomerangPages(ImportType::Notes)))->not->toContain('A newsletter');
    });

    it('names only fields an import reads', function (ImportType $type) {
        $keys = array_map(fn ($field): string => $field->key, app(ImportFieldCatalog::class)->fields($type));

        expect(array_diff(bloomerang()->fields($type), $keys))->toBe([]);
    })->with([ImportType::Funds, ImportType::Campaigns, ImportType::Constituents, ImportType::Gifts, ImportType::Notes]);
});

describe('reading a page at a time', function () {
    beforeEach(fn () => config(['donoros-bloomerang.page_size' => 2]));

    it('asks for constituents in order of their IDs, and transactions, notes, and interactions in the order they were created', function () {
        foreach ([ImportType::Funds, ImportType::Constituents, ImportType::Gifts, ImportType::Notes] as $type) {
            bloomerangPages($type);
        }

        $sorts = [];

        foreach ($this->bloomerang->queries as [$list, $query]) {
            $sorts[$list] ??= ($query['orderBy'] ?? 'none').' '.($query['orderDirection'] ?? '');
        }

        expect($sorts)->toBe([
            'funds' => 'none ',
            'constituents' => 'Id Asc',
            'emails' => 'none ',
            'phones' => 'none ',
            'transactions' => 'CreatedDate Asc',
            'softcredits' => 'none ',
            'refunds' => 'none ',
            'notes' => 'CreatedDate Asc',
            'interactions' => 'CreatedDate Asc',
        ]);
    });

    it('reads every page of a list until a short one, and says how many records there are', function () {
        $pages = bloomerangPages(ImportType::Gifts);

        expect(array_map(fn (SourcePage $page): array => array_values(array_unique(array_column($page->rows, 'legacy_gift_id'))), $pages))->toBe([
            ['3001', '3002'], ['3003', 'R-8001', '3004'], ['3005'], ['3007'], [],
        ])
            ->and(array_unique(array_column($pages, 'total')))->toBe([8]);
    });

    it('reads a list in no order again from the start when its order changes while it is read', function () {
        $this->bloomerang->whileRead = function (FakeBloomerang $bloomerang, string $list, int $skip): void {
            if ($list === 'funds' && $skip === 2) {
                // Bloomerang now gives the funds in another order.
                $bloomerang->replace('funds', array_reverse(BloomerangRecords::funds()));
            }
        };

        expect(fn () => bloomerangPages(ImportType::Funds))->toThrow(
            ImportSourceChangedException::class,
            'Bloomerang said it held 3 funds when reading began, and 2 were read, so records changed in Bloomerang while they were read.',
        );
    });

    it('passes over a record it has read once already', function () {
        $this->bloomerang->whileRead = function (FakeBloomerang $bloomerang, string $list, int $skip): void {
            if ($list === 'transactions' && $skip === 2) {
                // A transaction created at the very start moves the rest along by one.
                $bloomerang->with('transactions', [[...BloomerangRecords::transactions()[3], 'Id' => 2999, 'AuditTrail' => ['CreatedDate' => '2025-01-01T00:00:00Z']]]);
            }
        };

        // Transaction 3002 is split in two, and is two rows.
        expect(array_column(bloomerangRows(ImportType::Gifts), 'legacy_gift_id'))->toBe(['3001', '3002', '3002', '3003', 'R-8001', '3004', '3005', '3007']);
    });

    it('reads again from the start when records created at one moment come in another order on the next page', function () {
        $this->bloomerang->shuffleTies();

        expect(fn () => bloomerangPages(ImportType::Gifts))->toThrow(
            ImportSourceChangedException::class,
            'Bloomerang said it held 8 transactions when reading began, and 7 were read, so records changed in Bloomerang while they were read.',
        );
    });

    it('reads a kind again from the start when a record was deleted from a page already read', function () {
        $this->bloomerang->whileRead = function (FakeBloomerang $bloomerang, string $list, int $skip): void {
            if ($list === 'constituents' && $skip === 2) {
                $bloomerang->delete('constituents', 1001);
            }
        };

        expect(fn () => bloomerangPages(ImportType::Constituents))->toThrow(ImportSourceChangedException::class, 'Bloomerang said it held 5 constituents');
    });

    it('stops when Bloomerang gives a page out of the order it was asked for', function (string $order, array $page) {
        expect(fn () => (new ReadPosition($order))->advance(array_map(fn (array $values): Record => new Record($values), $page), 2, 'records'))
            ->toThrow(RuntimeException::class, 'Bloomerang did not give its records in the order asked for');
    })->with([
        // The extension's classes load once the application starts, so each order is read when its test runs.
        'IDs falling' => [fn (): string => ReadPosition::BY_ID, [['Id' => '9'], ['Id' => '3']]],
        'an ID twice' => [fn (): string => ReadPosition::BY_ID, [['Id' => '9'], ['Id' => '9']]],
        'moments falling' => [fn (): string => ReadPosition::BY_CREATED, [['Id' => '3', 'AuditTrail' => ['CreatedDate' => '2025-04-12T15:00:01Z']], ['Id' => '4', 'AuditTrail' => ['CreatedDate' => '2025-04-12T15:00:00.999Z']]]],
    ]);

    it('stops when a record does not say when it was created', function () {
        expect(fn () => (new ReadPosition(ReadPosition::BY_CREATED))->advance([new Record(['Id' => '3', 'AuditTrail' => ['CreatedDate' => 'soon']])], 1, 'notes'))
            ->toThrow(RuntimeException::class, 'Bloomerang gave one of its notes without the time it was created, so DonorOS cannot read them in order.');
    });

    it('stops rather than read a constituent\'s email addresses without end', function () {
        config(['donoros-bloomerang.page_size' => 50]);
        $this->bloomerang->with('emails', array_map(
            fn (int $id): array => ['Id' => 100_000 + $id, 'AccountId' => 1001, 'Type' => 'Home', 'Value' => "marcus{$id}@example.org", 'IsPrimary' => false, 'IsBad' => false],
            range(1, 10_001),
        ));

        expect(fn () => bloomerang()->page(ImportType::Constituents, null))
            ->toThrow(RuntimeException::class, 'Bloomerang gave more than 10,000 records from [GET /emails] for one page of records, so DonorOS stopped reading them.');
    });

    it('stops with the reason when more records were created at one moment than a cursor can remember', function () {
        $ids = array_map(strval(...), range(1, ReadPosition::MOST_REMEMBERED));
        $position = new ReadPosition(ReadPosition::BY_CREATED, last: '2025-04-12T15:00:00.000000', ids: $ids);
        $record = new Record(['Id' => '99999', 'AuditTrail' => ['CreatedDate' => '2025-04-12T15:00:00Z']]);

        expect(fn () => $position->advance([$record], 10_000, 'transactions'))
            ->toThrow(ImportSourceUnavailableException::class, 'More than 5,000 transactions were created in Bloomerang at the same moment, more than DonorOS can read in order.');
    });
});

describe('when Bloomerang cannot be read', function () {
    it('waits as long as Bloomerang asks when it has taken too many requests', function (array $headers, int $wait, string $message) {
        $this->travelTo('2026-12-17 10:00:00');
        $this->bloomerang->failNext(429, $headers);

        try {
            bloomerang()->page(ImportType::Funds, null);
            $this->fail('A request Bloomerang refused was taken for an answer.');
        } catch (ImportSourceUnavailableException $exception) {
            expect($exception->retryAfterSeconds)->toBe($wait)
                ->and($exception->getMessage())->toBe($message);
        }
    })->with([
        'for the seconds it says' => [['Retry-After' => '120'], 120, 'Bloomerang has taken as many requests as it allows for now. Reading carries on in about 2 minutes.'],
        'until the moment its limit is reset' => [['X-RateLimit-Reset' => (string) strtotime('2026-12-17 10:05:00 UTC')], 300, 'Bloomerang has taken as many requests as it allows for now. Reading carries on in about 5 minutes.'],
        'for the seconds until its limit is reset' => [['X-RateLimit-Reset' => '90'], 90, 'Bloomerang has taken as many requests as it allows for now. Reading carries on in about 2 minutes.'],
        'a minute when it does not say' => [[], 60, 'Bloomerang has taken as many requests as it allows for now. Reading carries on in about 1 minute.'],
    ]);

    it('asks again in a minute when Bloomerang cannot be reached or fails', function (Closure $fail) {
        $fail($this->bloomerang);

        try {
            bloomerang()->page(ImportType::Funds, null);
            $this->fail('A failed request was taken for an answer.');
        } catch (ImportSourceUnavailableException $exception) {
            expect($exception->retryAfterSeconds)->toBe(60);
        }
    })->with([
        'no connection' => [fn (FakeBloomerang $bloomerang) => $bloomerang->dropNext()],
        'an error of its own' => [fn (FakeBloomerang $bloomerang) => $bloomerang->failNext(503)],
    ]);

    it('says the key was refused, and waits for a person', function () {
        $this->bloomerang->refuseKey();

        try {
            bloomerang()->page(ImportType::Funds, null);
            $this->fail('A refused key was taken for an answer.');
        } catch (ImportSourceUnavailableException $exception) {
            expect($exception->getMessage())->toBe('Bloomerang refused the API key. Check EXT_BLOOMERANG_API_KEY, and carry on.')
                ->and($exception->retryAfterSeconds)->toBeNull();
        }
    });

    it('never repeats what Bloomerang answered', function (int $status, string $body, string $message) {
        $this->bloomerang->failNext($status, [], $body);

        try {
            bloomerang()->page(ImportType::Funds, null);
            $this->fail('An answer that could not be used was taken for records.');
        } catch (RuntimeException $exception) {
            expect($exception->getMessage())->toBe($message)
                ->and($exception->getPrevious())->toBeNull();
        }
    })->with([
        'a refused request' => [400, '{"Message":"Unknown field for Marcus Castellano, mcastellano@work.example"}', 'Bloomerang refused [GET /funds] with status 400.'],
        'not JSON' => [200, '<html>Marcus Castellano</html>', 'Bloomerang answered [GET /funds] with something other than the records it was asked for.'],
        'no results' => [200, '{"Message": "Marcus Castellano"}', 'Bloomerang answered [GET /funds] with something other than the records it was asked for.'],
    ]);

    it('is not connected without a key, and says what to set', function () {
        config(['donoros-bloomerang.api_key' => ' ']);

        expect(bloomerang()->isConnected())->toBeFalse()
            ->and(bloomerang()->connectionSettings()->variables)->toBe(['EXT_BLOOMERANG_API_KEY'])
            ->and(fn () => bloomerang()->page(ImportType::Funds, null))->toThrow(ImportSourceUnavailableException::class, 'Bloomerang is not connected. Set EXT_BLOOMERANG_API_KEY, and carry on.')
            ->and($this->bloomerang->sent)->toBe([]);
    });

    it('reads from the address it is given', function () {
        config(['donoros-bloomerang.api_url' => 'https://api.bloomerang.example/v2']);

        expect(fn () => bloomerang()->page(ImportType::Funds, null))->toThrow(StrayRequestException::class, 'https://api.bloomerang.example/v2/funds');
    });
});

describe('testing the connection', function () {
    it('names the database the key reads', function () {
        expect(bloomerang()->testConnection())->toEqual(new ConnectionCheck(true, 'Connected to Riverside Food Bank in Bloomerang.'))
            ->and($this->bloomerang->sent)->toBe(['GET /database']);
    });

    it('never throws, whatever Bloomerang answers', function (Closure $fail, string $message) {
        $fail($this->bloomerang);

        expect(bloomerang()->testConnection())->toEqual(new ConnectionCheck(false, $message));
    })->with([
        'a refused key' => [fn (FakeBloomerang $bloomerang) => $bloomerang->refuseKey(), 'Bloomerang refused the API key. Check EXT_BLOOMERANG_API_KEY, and carry on.'],
        'no connection' => [fn (FakeBloomerang $bloomerang) => $bloomerang->dropNext(), 'Bloomerang could not be reached. DonorOS asks again in a minute.'],
        'an answer that is not JSON' => [fn (FakeBloomerang $bloomerang) => $bloomerang->failNext(200, [], '<html></html>'), 'Bloomerang answered in a way DonorOS did not expect. Check EXT_BLOOMERANG_API_URL.'],
        'an address with nothing there' => [fn (FakeBloomerang $bloomerang) => $bloomerang->failNext(404), 'Bloomerang answered in a way DonorOS did not expect. Check EXT_BLOOMERANG_API_URL.'],
    ]);
});

describe('only reading', function () {
    it('makes no request but those that read', function () {
        foreach (bloomerang()->recordTypes() as $type) {
            bloomerangPages($type);
        }

        bloomerang()->testConnection();
        $asked = array_values(array_unique($this->bloomerang->sent));

        expect($asked)->toEqualCanonicalizing(BloomerangApi::READS);
    });

    it('refuses any other request before it is sent', function (string $method, string $path) {
        expect(fn () => BloomerangApi::mustRead($method, $path))->toThrow(LogicException::class, 'This source only reads.');
    })->with([
        'recording a transaction' => ['POST', '/transaction'],
        'changing a constituent' => ['PUT', '/constituent/1001'],
        'deleting a note' => ['DELETE', '/note/9001'],
        'a list read with another verb' => ['POST', '/transactions'],
        'reading what it does not read' => ['GET', '/constituent/1001/timeline'],
    ]);

    it('hands over no detail of a card or a bank account', function () {
        $handedOver = json_encode(bloomerangPages(ImportType::Gifts));

        expect($handedOver)->not->toContain('4242')
            ->and($handedOver)->not->toContain('6789')
            ->and($handedOver)->not->toContain('021000021')
            ->and($handedOver)->not->toContain('Visa');
    });
});
