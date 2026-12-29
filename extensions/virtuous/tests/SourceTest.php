<?php

declare(strict_types=1);

use App\Contracts\Imports\Data\SourcePage;
use App\Contracts\Payments\Data\ConnectionCheck;
use App\Enums\ImportType;
use App\Exceptions\ImportSourceChangedException;
use App\Exceptions\ImportSourceUnavailableException;
use App\Services\Imports\ImportFieldCatalog;
use App\Services\Imports\ImportSourceManager;
use DonorOS\Virtuous\Api\VirtuousApi;
use DonorOS\Virtuous\Testing\FakeVirtuous;
use DonorOS\Virtuous\Testing\VirtuousRecords;
use DonorOS\Virtuous\VirtuousSource;
use Illuminate\Support\Facades\Cache;

/*
 * Virtuous as a source: what each kind of record becomes, how it is read a
 * page at a time, and what happens when Virtuous cannot be read, or its
 * records change while they are read. Virtuous is never reached: FakeVirtuous
 * answers as its published reference says it does.
 */

function virtuous(): VirtuousSource
{
    $source = app(ImportSourceManager::class)->find(VirtuousSource::KEY);

    expect($source)->toBeInstanceOf(VirtuousSource::class);

    return $source;
}

/**
 * Every page of a kind, read to the end.
 *
 * @return list<SourcePage>
 */
function virtuousPages(ImportType $type): array
{
    $pages = [];
    $cursor = null;

    do {
        $page = virtuous()->page($type, $cursor);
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
function virtuousRows(ImportType $type): array
{
    return array_values(array_map(
        fn (array $row): array => array_filter($row, fn (string $value): bool => $value !== ''),
        array_merge(...array_map(fn (SourcePage $page): array => $page->rows, virtuousPages($type))),
    ));
}

/**
 * What every page of a kind left out, added up.
 *
 * @return array<string, int>
 */
function virtuousLeftOut(ImportType $type): array
{
    $counts = [];

    foreach (virtuousPages($type) as $page) {
        foreach ($page->leftOut as $what => $count) {
            $counts[$what] = ($counts[$what] ?? 0) + $count;
        }
    }

    return $counts;
}

beforeEach(function () {
    $this->virtuous = VirtuousRecords::install();
});

describe('what each kind becomes', function () {
    it('reads projects as funds', function () {
        expect(virtuousRows(ImportType::Funds))->toBe([
            ['legacy_id' => '1503', 'name' => 'Building Renovation', 'code' => 'CAP-RENO', 'gl_code' => '4400', 'description' => 'The new kitchen and loading dock.', 'active' => 'yes'],
            ['legacy_id' => '1504', 'name' => 'Food Pantry', 'code' => 'PANTRY', 'gl_code' => '4000', 'active' => 'yes'],
            ['legacy_id' => '1505', 'name' => 'Holiday Meals 2019', 'code' => 'HM19', 'active' => 'no'],
        ]);
    });

    it('reads campaigns, and takes a goal of nothing for no goal', function () {
        expect(virtuousRows(ImportType::Campaigns))->toBe([
            ['legacy_id' => '2010', 'name' => 'Spring Appeal 2025', 'description' => 'Direct mail and email in April.', 'starts_on' => '2025-04-01', 'ends_on' => '2025-06-30', 'goal' => '50000.0', 'archived' => 'no'],
            ['legacy_id' => '2011', 'name' => 'Year-End 2024', 'starts_on' => '2024-11-01', 'ends_on' => '2024-12-31', 'archived' => 'yes'],
        ]);
    });

    it('reads a household as its people, and an organization as itself and the people it lists', function () {
        expect(virtuousRows(ImportType::Constituents))->toBe([
            [
                'legacy_id' => 'I-200234', 'type' => 'individual', 'prefix' => 'Mr.', 'first_name' => 'Marcus', 'middle_name' => 'David', 'last_name' => 'Castellano',
                // The primary email address and phone number first, and an archived one not at all.
                'email' => 'mcastellano@work.example', 'other_emails' => 'marcus.castellano@example.org', 'phone' => '(555) 012-3401', 'other_phones' => '(555) 012-3400',
                'household_key' => '100234', 'household_role' => 'primary', 'address_line1' => '219 Oak Hill Drive', 'city' => 'Springfield', 'region' => 'OR', 'postal_code' => '97478', 'country' => 'United States',
            ],
            [
                'legacy_id' => 'I-200235', 'type' => 'individual', 'prefix' => 'Mrs.', 'first_name' => 'Elena', 'middle_name' => 'Maria', 'last_name' => 'Castellano',
                'email' => 'elena.castellano@example.org', 'do_not_email' => 'yes',
                'household_key' => '100234', 'household_role' => 'spouse', 'address_line1' => '219 Oak Hill Drive', 'city' => 'Springfield', 'region' => 'OR', 'postal_code' => '97478', 'country' => 'United States',
            ],
            [
                'legacy_id' => 'C-100300', 'type' => 'organization', 'organization_name' => 'Riverbend Community Foundation',
                'address_line1' => '1 Riverbend Plaza', 'address_line2' => 'Suite 400', 'city' => 'Eugene', 'region' => 'OR', 'postal_code' => '97401', 'country' => 'United States',
            ],
            // Someone an organization lists is a person of their own, in no household of the organization's and at no address of its.
            ['legacy_id' => 'I-200300', 'type' => 'individual', 'first_name' => 'Priya', 'last_name' => 'Natarajan', 'email' => 'priya@riverbend.example', 'phone' => '(555) 019-4400', 'affiliation_legacy_id' => 'C-100300'],
            [
                'legacy_id' => 'I-200500', 'type' => 'individual', 'first_name' => 'June', 'last_name' => 'Okafor', 'deceased' => 'yes',
                'household_key' => '100500', 'household_role' => 'primary', 'address_line1' => '88 Elm Street', 'city' => 'Salem', 'region' => 'OR', 'postal_code' => '97301', 'country' => 'United States',
            ],
        ])
            ->and(virtuousLeftOut(ImportType::Constituents))->toBe(['merged contacts' => 1, 'household contacts with no individual' => 1])
            // Archived contacts are part of the history, and are asked for.
            ->and(array_column($this->virtuous->bodies, 'includeArchived'))->toContain(true);
    });

    it('reads a gift as a row for each project it went to, with its exact amounts', function () {
        expect(virtuousRows(ImportType::Gifts))->toBe([
            [
                'legacy_gift_id' => '500142', 'constituent_legacy_id' => 'I-200234', 'currency' => 'USD', 'gift_date' => '2025-04-12', 'memo' => 'Renovation pledge payment',
                'payment_method' => 'check', 'campaign_legacy_id' => '2010', 'acknowledged' => 'yes', 'amount' => '1000.0', 'fund_legacy_id' => '1503',
            ],
            // A gift that names no one in a household is its primary individual's. Its parts share its ID.
            ['legacy_gift_id' => '500143', 'constituent_legacy_id' => 'I-200234', 'currency' => 'USD', 'gift_date' => '2024-12-30', 'payment_method' => 'card', 'campaign_legacy_id' => '2011', 'amount' => '150.10', 'fund_legacy_id' => '1503'],
            ['legacy_gift_id' => '500143', 'constituent_legacy_id' => 'I-200234', 'currency' => 'USD', 'gift_date' => '2024-12-30', 'payment_method' => 'card', 'campaign_legacy_id' => '2011', 'amount' => '99.90', 'fund_legacy_id' => '1504'],
            // A segment with no campaign gives the gift none.
            ['legacy_gift_id' => '500144', 'constituent_legacy_id' => 'I-200235', 'currency' => 'USD', 'gift_date' => '2025-01-15', 'payment_method' => 'cash', 'tax_deductible' => '0', 'amount' => '75.5', 'fund_legacy_id' => '1504'],
            // An organization's gift is the organization's, whichever of its people it names.
            ['legacy_gift_id' => '500150', 'constituent_legacy_id' => 'C-100300', 'currency' => 'USD', 'gift_date' => '2025-02-01', 'payment_method' => 'ach', 'amount' => '5000', 'fund_legacy_id' => '1504'],
            [
                'legacy_gift_id' => '500151', 'constituent_legacy_id' => 'C-100300', 'currency' => 'USD', 'gift_date' => '2025-03-03', 'memo' => '10 shares of an index fund',
                'payment_method' => 'stock', 'asset_description' => '10 shares of an index fund', 'amount' => '1250', 'fund_legacy_id' => '1503',
            ],
            ['legacy_gift_id' => '500160', 'constituent_legacy_id' => 'I-200235', 'currency' => 'USD', 'gift_date' => '2025-01-20', 'memo' => 'Returned', 'amount' => '-75.5', 'refund_of_legacy_gift_id' => '500144'],
            // A reversal that does not name its gift is handed over as it is: the gift its notes mention is never taken from them.
            ['legacy_gift_id' => '500161', 'constituent_legacy_id' => 'I-200234', 'currency' => 'USD', 'gift_date' => '2025-05-01', 'memo' => 'Reverses gift 500142 in part', 'amount' => '-50.00'],
            ['legacy_gift_id' => '500170', 'constituent_legacy_id' => 'I-200500', 'currency' => 'EUR', 'gift_date' => '2024-06-01', 'payment_method' => 'cash', 'amount' => '20.00', 'fund_legacy_id' => '1504'],
        ]);
    });

    it('reads an amount written with an exponent as the amount it is, never through a float', function () {
        $this->virtuous->with('gifts', [[
            'id' => 500180, 'contactId' => 100300, 'giftType' => 'Cash', 'giftDate' => '2025-07-01T00:00:00Z', 'currencyCode' => 'USD',
            // As a float, 0.1 and 0.2 do not make 0.3.
            'amount' => FakeVirtuous::number('3.0E-1'),
            'giftDesignations' => [['projectId' => 1503, 'amountDesignated' => FakeVirtuous::number('0.1')], ['projectId' => 1504, 'amountDesignated' => FakeVirtuous::number('2E-1')]],
        ]]);

        $amounts = array_map(fn (array $row): string => $row['amount'], array_values(array_filter(virtuousRows(ImportType::Gifts), fn (array $row): bool => $row['legacy_gift_id'] === '500180')));

        expect($amounts)->toBe(['0.1', '0.2'])
            ->and(array_column(virtuousRows(ImportType::Gifts), 'amount', 'legacy_gift_id')['500151'])->toBe('1250');
    });

    it('takes a gift whose parts do not add up to it for one gift of its whole amount', function () {
        $this->virtuous->replace('gifts', [[
            'id' => 1, 'contactId' => 100234, 'contactIndividualId' => 200234, 'giftType' => 'Cash', 'giftDate' => '2025-01-01T00:00:00Z', 'amount' => '100.00', 'currencyCode' => 'USD',
            'giftDesignations' => [['projectId' => 1503, 'amountDesignated' => '60.00'], ['projectId' => 1504, 'amountDesignated' => '30.00']],
        ]]);

        expect(virtuousRows(ImportType::Gifts))->toBe([
            ['legacy_gift_id' => '1', 'constituent_legacy_id' => 'I-200234', 'currency' => 'USD', 'gift_date' => '2025-01-01', 'payment_method' => 'cash', 'amount' => '100.00'],
        ]);
    });

    it('reads a note with who wrote it, under the constituent its contact\'s records go to, and leaves a private one out', function () {
        expect(virtuousRows(ImportType::Notes))->toBe([
            ['legacy_id' => '850021', 'constituent_legacy_id' => 'I-200234', 'occurred_on' => '2025-10-05', 'type' => 'call', 'body' => "Written in Virtuous by Development Team.\n\nThanked Marcus for the renovation gift."],
            ['legacy_id' => '850033', 'constituent_legacy_id' => 'C-100300', 'occurred_on' => '2025-11-02', 'type' => 'meeting', 'subject' => 'Site Visit', 'body' => "Written in Virtuous by Ana Ruiz.\n\nToured the pantry with Priya."],
        ])
            ->and(virtuousLeftOut(ImportType::Notes))->toBe(['private notes' => 1])
            // The private note's words are nowhere in what was handed over.
            ->and(json_encode(virtuousPages(ImportType::Notes)))->not->toContain('A private matter');
    });

    it('names only fields an import reads', function (ImportType $type) {
        $keys = array_map(fn ($field): string => $field->key, app(ImportFieldCatalog::class)->fields($type));

        expect(array_diff(virtuous()->fields($type), $keys))->toBe([]);
    })->with([ImportType::Funds, ImportType::Campaigns, ImportType::Constituents, ImportType::Gifts, ImportType::Notes]);
});

describe('reading a page at a time', function () {
    beforeEach(fn () => config(['donoros-virtuous.page_size' => 2]));

    it('asks for each page by its place, in order of the records\' IDs, and stops after a short page', function () {
        $pages = virtuousPages(ImportType::Funds);

        expect(array_map(fn (SourcePage $page): array => array_column($page->rows, 'legacy_id'), $pages))->toBe([['1503', '1504'], ['1505']])
            ->and(array_column($pages, 'total'))->toBe([3, 3])
            ->and($this->virtuous->sent)->toBe(['POST /api/Project/Query', 'POST /api/Project/Query']);
    });

    it('reads the contacts before the gifts, looks up each segment once, and lets go of what it kept at the end', function () {
        $pages = virtuousPages(ImportType::Gifts);

        expect(array_count_values($this->virtuous->sent))->toBe([
            'POST /api/Contact/Query/FullContact' => 3,
            'POST /api/Gift/Query/FullGift' => 5,
            'GET /api/Segment/5100' => 1,
            'GET /api/Segment/5101' => 1,
            'GET /api/Segment/5102' => 1,
        ])
            // While the contacts are read, a page hands over nothing. A gift split between two projects is two rows.
            ->and(array_map(fn (SourcePage $page): int => count($page->rows), $pages))->toBe([0, 0, 0, 0, 3, 2, 2, 2, 0])
            ->and(Cache::get('donoros-virtuous:directory:'.$pages[1]->next['directory'].':bounds'))->toBeNull();
    });

    it('reads the contacts again when the cache let them go, and carries on with the gifts from where they stood', function () {
        $cursor = null;

        do {
            $page = virtuous()->page(ImportType::Gifts, $cursor);
            $cursor = $page->next;
        } while ($page->rows === []);

        Cache::flush();
        $page = virtuous()->page(ImportType::Gifts, $cursor);

        expect($page->rows)->toBe([])
            ->and($page->next['directory'])->not->toBe($cursor['directory'])
            ->and($page->next['records'])->toBe($cursor['records']);

        $rows = [];
        $cursor = $page->next;

        while ($cursor !== null) {
            $page = virtuous()->page(ImportType::Gifts, $cursor);
            $rows = [...$rows, ...$page->rows];
            $cursor = $page->next;
        }

        expect(array_column($rows, 'legacy_gift_id'))->toBe(['500144', '500150', '500151', '500160', '500161', '500170'])
            ->and(array_column($rows, 'constituent_legacy_id', 'legacy_gift_id')['500151'])->toBe('C-100300');
    });

    it('reads the contacts again when the cache let part of them go, and hands over nothing of that page until it has', function () {
        $cursor = null;

        do {
            $page = virtuous()->page(ImportType::Gifts, $cursor);
            $cursor = $page->next;
        } while ($page->rows === []);

        Cache::forget('donoros-virtuous:directory:'.$cursor['directory'].':0');
        $page = virtuous()->page(ImportType::Gifts, $cursor);

        expect($page->rows)->toBe([])
            ->and($page->next['directory'])->not->toBe($cursor['directory'])
            ->and($page->next['records'])->toBe($cursor['records'])
            ->and(Cache::get('donoros-virtuous:directory:'.$cursor['directory'].':bounds'))->toBeNull();
    });

    it('reads a kind again from the start when a record was deleted from a page already read', function () {
        $this->virtuous->whileRead = function (FakeVirtuous $virtuous, string $kind, int $skip): void {
            if ($kind === 'projects' && $skip === 2) {
                $virtuous->delete('projects', 1503);
            }
        };

        expect(fn () => virtuousPages(ImportType::Funds))->toThrow(
            ImportSourceChangedException::class,
            'Virtuous said it held 3 projects when reading began, and 2 were read, so records changed in Virtuous while they were read.',
        );
    });

    it('passes over a record it has read once already', function () {
        $this->virtuous->whileRead = function (FakeVirtuous $virtuous, string $kind, int $skip): void {
            if ($kind === 'projects' && $skip === 2) {
                // Read again from one place back, as if a record before it had been added.
                $virtuous->with('projects', [['id' => 1, 'name' => 'Added while it was read', 'isActive' => true]]);
            }
        };

        expect(array_column(virtuousRows(ImportType::Funds), 'legacy_id'))->toBe(['1503', '1504', '1505']);
    });

    it('stops when Virtuous gives a page out of the order of its IDs', function () {
        $this->virtuous->unsorted()->replace('projects', [['id' => 9, 'name' => 'Nine'], ['id' => 3, 'name' => 'Three']]);

        expect(fn () => virtuousPages(ImportType::Funds))->toThrow(RuntimeException::class, 'Virtuous did not give its records in order of their IDs');
    });
});

describe('when Virtuous cannot be read', function () {
    it('waits as long as Virtuous asks when it has taken too many requests', function (array $headers, int $wait, string $message) {
        $this->travelTo('2026-12-17 10:00:00');
        $this->virtuous->failNext(429, $headers);

        try {
            virtuous()->page(ImportType::Funds, null);
            $this->fail('A request Virtuous refused was taken for an answer.');
        } catch (ImportSourceUnavailableException $exception) {
            expect($exception->retryAfterSeconds)->toBe($wait)
                ->and($exception->getMessage())->toBe($message);
        }
    })->with([
        'for the seconds it says' => [['Retry-After' => '120'], 120, 'Virtuous has taken as many requests as it allows for now. Reading carries on in about 2 minutes.'],
        'until its limit is reset' => [['X-RateLimit-Reset' => (string) strtotime('2026-12-17 10:05:00 UTC')], 300, 'Virtuous has taken as many requests as it allows for now. Reading carries on in about 5 minutes.'],
        'no longer than DonorOS waits on its own' => [['X-RateLimit-Reset' => (string) strtotime('2026-12-17 10:40:00 UTC')], 900, 'Virtuous has taken as many requests as it allows for now. Reading carries on in about 40 minutes.'],
        'a minute when it does not say' => [[], 60, 'Virtuous has taken as many requests as it allows for now. Reading carries on in about 1 minute.'],
    ]);

    it('asks again in a minute when Virtuous cannot be reached or fails', function (Closure $fail) {
        $fail($this->virtuous);

        expect(fn () => virtuous()->page(ImportType::Funds, null))->toThrow(ImportSourceUnavailableException::class);

        try {
            $fail($this->virtuous);
            virtuous()->page(ImportType::Funds, null);
        } catch (ImportSourceUnavailableException $exception) {
            expect($exception->retryAfterSeconds)->toBe(60);
        }
    })->with([
        'no connection' => [fn (FakeVirtuous $virtuous) => $virtuous->dropNext()],
        'an error of its own' => [fn (FakeVirtuous $virtuous) => $virtuous->failNext(503)],
    ]);

    it('says the key was refused, and waits for a person', function () {
        $this->virtuous->refuseKey();

        try {
            virtuous()->page(ImportType::Funds, null);
            $this->fail('A refused key was taken for an answer.');
        } catch (ImportSourceUnavailableException $exception) {
            expect($exception->getMessage())->toBe('Virtuous refused the API key. Check EXT_VIRTUOUS_API_KEY and what the key may read, and carry on.')
                ->and($exception->retryAfterSeconds)->toBeNull();
        }
    });

    it('never repeats what Virtuous answered when it refuses a request', function () {
        $this->virtuous->failNext(400, [], '{"message":"Unknown field for Marcus Castellano, mcastellano@work.example"}');

        try {
            virtuous()->page(ImportType::Funds, null);
            $this->fail('A refused request was taken for an answer.');
        } catch (RuntimeException $exception) {
            expect($exception->getMessage())->toBe('Virtuous refused [POST /api/Project/Query] with status 400.')
                ->and($exception->getPrevious())->toBeNull();
        }
    });

    it('never repeats an answer it could not read', function (string $body) {
        $this->virtuous->failNext(200, [], $body);

        try {
            virtuous()->page(ImportType::Funds, null);
            $this->fail('An answer that could not be read was taken for records.');
        } catch (RuntimeException $exception) {
            expect($exception->getMessage())->toBe('Virtuous answered [POST /api/Project/Query] with something other than the records it was asked for.')
                ->and($exception->getPrevious())->toBeNull();
        }
    })->with([
        'not JSON' => ['<html>Marcus Castellano 1e99999</html>'],
        'a number too long to write out' => ['{"list": [{"id": 1e99999, "name": "Marcus Castellano"}], "total": 1}'],
        'no list' => ['{"message": "Marcus Castellano"}'],
    ]);

    it('is not connected without a key, and says what to set', function () {
        config(['donoros-virtuous.api_key' => '']);

        expect(virtuous()->isConnected())->toBeFalse()
            ->and(virtuous()->connectionSettings()->variables)->toBe(['EXT_VIRTUOUS_API_KEY'])
            ->and(fn () => virtuous()->page(ImportType::Funds, null))->toThrow(ImportSourceUnavailableException::class, 'Virtuous is not connected. Set EXT_VIRTUOUS_API_KEY, and carry on.')
            ->and($this->virtuous->sent)->toBe([]);
    });
});

describe('testing the connection', function () {
    it('names the organization the key reads', function () {
        expect(virtuous()->testConnection())->toEqual(new ConnectionCheck(true, 'Connected to Riverside Food Bank in Virtuous.'))
            ->and($this->virtuous->sent)->toBe(['GET /api/Organization/Current']);
    });

    it('never throws, whatever Virtuous answers', function (Closure $fail, string $message) {
        $fail($this->virtuous);

        expect(virtuous()->testConnection())->toEqual(new ConnectionCheck(false, $message));
    })->with([
        'a refused key' => [fn (FakeVirtuous $virtuous) => $virtuous->refuseKey(), 'Virtuous refused the API key. Check EXT_VIRTUOUS_API_KEY and what the key may read, and carry on.'],
        'no connection' => [fn (FakeVirtuous $virtuous) => $virtuous->dropNext(), 'Virtuous could not be reached. DonorOS asks again in a minute.'],
        'an answer that is not JSON' => [fn (FakeVirtuous $virtuous) => $virtuous->failNext(200, [], '<html></html>'), 'Virtuous answered in a way DonorOS did not expect. Check EXT_VIRTUOUS_API_URL.'],
        'an address with nothing there' => [fn (FakeVirtuous $virtuous) => $virtuous->failNext(404), 'Virtuous answered in a way DonorOS did not expect. Check EXT_VIRTUOUS_API_URL.'],
    ]);
});

describe('only reading', function () {
    it('makes no request but those that read', function () {
        foreach (virtuous()->recordTypes() as $type) {
            virtuousPages($type);
        }

        virtuous()->testConnection();
        $asked = array_values(array_unique(array_map(fn (string $request): string => (string) preg_replace('#/\d+$#', '/{id}', $request), $this->virtuous->sent)));

        expect(array_diff($asked, VirtuousApi::READS))->toBe([])
            ->and($asked)->toEqualCanonicalizing(VirtuousApi::READS);
    });

    it('refuses any other request before it is sent', function (string $method, string $path) {
        expect(fn () => VirtuousApi::mustRead($method, $path))->toThrow(LogicException::class, 'This source only reads.');
    })->with([
        'creating a gift' => ['POST', '/api/Gift'],
        'reversing a gift' => ['POST', '/api/Gift/ReversingTransaction'],
        'changing a contact' => ['PUT', '/api/Contact/100234'],
        'deleting a gift' => ['DELETE', '/api/Gift/500142'],
        'a query read with the wrong verb' => ['GET', '/api/Gift/Query/FullGift'],
        'reading a record it does not read' => ['GET', '/api/Contact/100234'],
    ]);

    it('hands over no detail of a payment it was given', function () {
        $handedOver = json_encode(virtuousPages(ImportType::Gifts));

        expect($handedOver)->not->toContain('4111111111111111')
            ->and($handedOver)->not->toContain('000123456789');
    });
});
