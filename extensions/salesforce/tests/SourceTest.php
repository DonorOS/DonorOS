<?php

declare(strict_types=1);

use App\Contracts\Imports\Data\SourcePage;
use App\Contracts\Payments\Data\ConnectionCheck;
use App\Enums\ExtensionKind;
use App\Enums\ImportType;
use App\Exceptions\ImportSourceUnavailableException;
use App\Services\Extensions\ExtensionRegistry;
use App\Services\Imports\ImportFieldCatalog;
use App\Services\Imports\ImportSourceManager;
use DonorOS\Salesforce\Api\SalesforceApi;
use DonorOS\Salesforce\Api\Soql;
use DonorOS\Salesforce\SalesforceExtension;
use DonorOS\Salesforce\SalesforceSource;
use DonorOS\Salesforce\Testing\FakeSalesforce;
use DonorOS\Salesforce\Testing\SalesforceRecords;
use Illuminate\Http\Client\StrayRequestException;

/*
 * Salesforce as a source: what each kind of record becomes, how each list
 * is read a page at a time, and what happens when Salesforce cannot be
 * read. Salesforce is never reached: FakeSalesforce answers in its place.
 */

function salesforce(): SalesforceSource
{
    $source = app(ImportSourceManager::class)->find(SalesforceSource::KEY);

    expect($source)->toBeInstanceOf(SalesforceSource::class);

    return $source;
}

/**
 * Every page of a kind, read to the end.
 *
 * @return list<SourcePage>
 */
function salesforcePages(ImportType $type): array
{
    $pages = [];
    $cursor = null;

    do {
        $page = salesforce()->page($type, $cursor);
        $pages[] = $page;
        expect($page->next === null || $page->next !== $cursor)->toBeTrue();
        $cursor = $page->next;
    } while ($cursor !== null && count($pages) < 500);

    return $pages;
}

/**
 * The rows of every page of a kind, each with only the values it has, and
 * each ID as its object's three characters and its place.
 *
 * @return list<array<string, string>>
 */
function salesforceRows(ImportType $type): array
{
    return array_values(array_map(
        fn (array $row): array => array_filter(array_map(SalesforceRecords::short(...), $row), fn (string $value): bool => $value !== ''),
        array_merge(...array_map(fn (SourcePage $page): array => $page->rows, salesforcePages($type))),
    ));
}

/**
 * What a call was refused with.
 */
function salesforceRefusal(Closure $call): Throwable
{
    try {
        $call();
    } catch (Throwable $exception) {
        return $exception;
    }

    throw new LogicException('A request that failed was taken for an answer.');
}

beforeEach(function () {
    $this->salesforce = SalesforceRecords::install();
});

describe('what each kind becomes', function () {
    it('reads General Accounting Units as funds', function () {
        expect(salesforceRows(ImportType::Funds))->toBe([
            ['legacy_id' => 'a0G-1', 'name' => 'Food Pantry', 'description' => 'Groceries and hot meals', 'active' => 'yes'],
            ['legacy_id' => 'a0G-2', 'name' => 'Building Renovation', 'active' => 'yes'],
            ['legacy_id' => 'a0G-3', 'name' => 'Holiday Meals 2019', 'active' => 'no'],
        ]);
    });

    it('reads each campaign after the campaign it is part of', function () {
        expect(salesforceRows(ImportType::Campaigns))->toBe([
            ['legacy_id' => '701-2', 'name' => 'Year-End 2024', 'starts_on' => '2024-11-01', 'ends_on' => '2024-12-31', 'active' => 'no'],
            ['legacy_id' => '701-3', 'name' => 'Annual Fund 2025', 'starts_on' => '2025-01-01', 'active' => 'yes'],
            ['legacy_id' => '701-1', 'name' => 'Spring Mailing', 'parent_legacy_id' => '701-3', 'starts_on' => '2025-04-01', 'ends_on' => '2025-06-30', 'active' => 'yes'],
            ['legacy_id' => '701-4', 'name' => 'Lapsed Donors', 'parent_legacy_id' => '701-1', 'active' => 'yes'],
        ]);
    });

    it('reads campaigns as deep as Salesforce keeps them, and drops an end date before the start', function () {
        $this->salesforce->with('Campaign', [
            ['Id' => SalesforceRecords::id('701', 5), 'Name' => 'Fourth', 'ParentId' => SalesforceRecords::id('701', 4), 'StartDate' => '2025-02-01', 'EndDate' => '2025-01-01'],
            ['Id' => SalesforceRecords::id('701', 6), 'Name' => 'Fifth', 'ParentId' => SalesforceRecords::id('701', 5)],
        ]);
        $pages = salesforcePages(ImportType::Campaigns);

        expect(array_column(salesforceRows(ImportType::Campaigns), 'legacy_id'))->toBe(['701-2', '701-3', '701-1', '701-4', '701-5', '701-6'])
            ->and(array_merge(...array_column($pages, 'leftOut')))->toBe(['end dates before the campaign starts' => 1]);
    });

    it('reads contacts as people and organization accounts as organizations, and no account that stands for people', function () {
        $home = ['address_line1' => '14 Alder Lane', 'address_line2' => 'Apartment 3', 'city' => 'Springfield', 'region' => 'OR', 'postal_code' => '97478', 'country' => 'United States'];

        expect(salesforceRows(ImportType::Constituents))->toBe([
            [
                'legacy_id' => '001-3', 'type' => 'organization', 'organization_name' => 'Larkfield Community Foundation', 'phone' => '(555) 555-0130',
                'address_line1' => '1 Larkfield Plaza', 'address_line2' => 'Suite 400', 'city' => 'Eugene', 'region' => 'OR', 'postal_code' => '97401', 'country' => 'United States',
            ],
            ['legacy_id' => '001-5', 'type' => 'organization', 'organization_name' => 'Brightwater Hardware'],
            [
                'legacy_id' => '003-1', 'type' => 'individual', 'prefix' => 'Ms.', 'first_name' => 'Marian', 'last_name' => 'Vale', 'household_key' => '001-1',
                'email' => 'marian.vale@example.org', 'other_emails' => 'marian@larkfield.example', 'phone' => '(555) 555-0102', 'other_phones' => '(555) 555-0101', ...$home, 'do_not_call' => 'yes',
            ],
            // The address that bounced is left out, wherever it is kept.
            ['legacy_id' => '003-2', 'type' => 'individual', 'first_name' => 'Theo', 'last_name' => 'Vale', 'household_key' => '001-1', 'email' => 'theo.vale@example.org', ...$home, 'do_not_email' => 'yes', 'affiliation_legacy_id' => '001-5'],
            ['legacy_id' => '003-3', 'type' => 'individual', 'first_name' => 'June', 'last_name' => 'Okafor', 'household_key' => '001-2', 'deceased' => 'yes'],
            // A contact of an organization is in no household that Salesforce keeps, and belongs to it. An account NPSP made for one person is no organization.
            ['legacy_id' => '003-4', 'type' => 'individual', 'first_name' => 'Dana', 'last_name' => 'Whitlock', 'email' => 'dana@larkfield.example', 'phone' => '(555) 555-0131', 'affiliation_legacy_id' => '001-3'],
            ['legacy_id' => '003-5', 'type' => 'individual', 'first_name' => 'Priya', 'last_name' => 'Anand', 'email' => 'priya.anand@example.org', 'do_not_email' => 'yes', 'do_not_call' => 'yes'],
        ]);
    });

    it('reads a middle name, a suffix, and a country\'s code where the organization keeps them', function () {
        $this->salesforce->withFields('Contact', 'MiddleName', 'Suffix', 'MailingCountryCode')->withFields('Account', 'BillingCountryCode')
            ->change('Contact', SalesforceRecords::id('003', 1), ['MiddleName' => 'Ruth', 'Suffix' => 'Jr.', 'MailingCountryCode' => 'US'])
            ->change('Account', SalesforceRecords::id('001', 3), ['BillingCountryCode' => 'CA']);
        $rows = array_column(salesforceRows(ImportType::Constituents), null, 'legacy_id');

        expect([$rows['003-1']['middle_name'], $rows['003-1']['suffix'], $rows['003-1']['country'], $rows['001-3']['country']])->toBe(['Ruth', 'Jr.', 'US', 'CA']);
    });

    it('leaves out a detail DonorOS cannot keep, and not the person', function () {
        $this->salesforce->change('Contact', SalesforceRecords::id('003', 1), [
            'npe01__HomeEmail__c' => 'none given', 'MobilePhone' => str_repeat('5', 33), 'MailingStreet' => null,
        ]);
        $page = salesforcePages(ImportType::Constituents)[1];

        expect($page->rows[0]['email'])->toBe('marian.vale@example.org')
            ->and($page->rows[0]['other_emails'])->toBe('marian@larkfield.example')
            ->and($page->rows[0])->not->toHaveKey('city')
            ->and($page->leftOut)->toMatchArray(['email addresses and phone numbers DonorOS cannot keep' => 2, 'addresses with no street' => 1]);
    });

    it('reads completed tasks and past events about a contact, those Salesforce archived with them', function () {
        expect(salesforceRows(ImportType::Notes))->toBe([
            ['legacy_id' => '00T-1', 'constituent_legacy_id' => '003-1', 'occurred_on' => '2025-04-14', 'type' => 'call', 'subject' => 'Thank-you call', 'body' => "Written in Salesforce by Avery Lindqvist.\n\nMarian asked about the spring renovation."],
            ['legacy_id' => '00T-4', 'constituent_legacy_id' => '003-2', 'occurred_on' => '2023-09-08', 'type' => 'email', 'subject' => 'Email: Pledge', 'body' => "Written in Salesforce by Avery Lindqvist.\n\nTheo will give monthly."],
            ['legacy_id' => '00U-1', 'constituent_legacy_id' => '003-4', 'occurred_on' => '2025-05-20', 'type' => 'meeting', 'subject' => 'Pantry tour', 'body' => "Written in Salesforce by Avery Lindqvist.\n\nWalked Dana through the new cold store."],
        ]);
    });

    it('takes the kind of a task from its type where the organization has one, and dates one still to come by when it was done', function () {
        $this->salesforce->withFields('Task', 'Type')
            ->change('Task', SalesforceRecords::id('00T', 1), ['TaskSubtype' => 'Task', 'Type' => 'Meeting', 'ActivityDate' => '2099-01-01', 'CompletedDateTime' => '2025-04-16T10:00:00.000+0000']);
        $rows = salesforceRows(ImportType::Notes);

        expect([$rows[0]['type'], $rows[0]['occurred_on']])->toBe(['meeting', '2025-04-16']);
    });

    it('hands over only fields it says it fills, and that an import knows', function () {
        foreach (salesforce()->recordTypes() as $type) {
            $known = app(ImportFieldCatalog::class)->keys($type);
            $filled = array_unique(array_merge(...array_map(array_keys(...), array_merge(...array_column(salesforcePages($type), 'rows')))));

            expect(array_diff(salesforce()->fields($type), $known))->toBe([])
                ->and(array_diff($filled, salesforce()->fields($type)))->toBe([]);
        }
    });

    it('is a source to move from, and says so', function () {
        expect(app(ExtensionRegistry::class)->find('salesforce'))->toBeInstanceOf(SalesforceExtension::class)
            ->and(app(ExtensionRegistry::class)->find('salesforce')?->kind())->toBe(ExtensionKind::MigrationSource)
            ->and(salesforce()->label())->toBe('Salesforce (Nonprofit Success Pack)');
    });
});

describe('an organization with one currency or several', function () {
    it('names no currency, and never asks for one, where there is only one', function () {
        expect(array_column(salesforceRows(ImportType::Gifts), 'currency'))->toBe([])
            ->and(array_filter($this->salesforce->queries, fn (string $query): bool => str_contains($query, 'CurrencyIsoCode')))->toBe([]);
    });

    it('reads each gift\'s currency where there are several, and asks once whether there are', function () {
        config(['donoros-salesforce.page_size' => 2]);
        $this->salesforce->withFields('Opportunity', 'CurrencyIsoCode')->change('Opportunity', SalesforceRecords::id('006', 7), ['CurrencyIsoCode' => 'CAD']);

        foreach (range(1, 6) as $place) {
            $this->salesforce->change('Opportunity', SalesforceRecords::id('006', $place), ['CurrencyIsoCode' => 'USD']);
        }

        expect(array_count_values(array_column(salesforceRows(ImportType::Gifts), 'currency')))->toBe(['USD' => 12, 'CAD' => 1])
            ->and(array_count_values($this->salesforce->sent)['GET /services/data/v62.0/sobjects/Opportunity/describe'])->toBe(1);
    });
});

describe('reading a page at a time', function () {
    it('reads every record once, however few come at a time', function (int $pageSize, int $atOnce) {
        $whole = array_map(salesforceRows(...), ImportType::cases());

        config(['donoros-salesforce.page_size' => $pageSize]);
        $this->salesforce->giveAtOnce($atOnce);

        expect(array_map(salesforceRows(...), ImportType::cases()))->toBe($whole);
    })->with([
        'one to a page' => [1, 2000],
        'two to a page' => [2, 2000],
        // Salesforce may give fewer than were asked for, and say that there are more.
        'one at a time, whatever was asked for' => [200, 1],
        'three at a time of a page of four' => [4, 3],
    ]);

    it('asks for the records after the last one it read, and never for a page by its number', function () {
        config(['donoros-salesforce.page_size' => 2]);
        salesforcePages(ImportType::Funds);
        $second = SalesforceRecords::id('a0G', 2);

        expect($this->salesforce->queries)->toBe([
            'SELECT Id, Name, npsp__Active__c, npsp__Description__c FROM npsp__General_Accounting_Unit__c ORDER BY Id LIMIT 2',
            "SELECT Id, Name, npsp__Active__c, npsp__Description__c FROM npsp__General_Accounting_Unit__c WHERE Id > '{$second}' ORDER BY Id LIMIT 2",
        ]);
    });

    it('passes over none and reads none twice when records come and go meanwhile', function () {
        config(['donoros-salesforce.page_size' => 2]);
        $this->salesforce->whileRead = function (FakeSalesforce $salesforce, string $query): void {
            if (str_contains($query, "FROM Contact WHERE Id > '".SalesforceRecords::id('003', 2)."'")) {
                // One that was read is deleted, and another is added at the end.
                $salesforce->delete('Contact', SalesforceRecords::id('003', 1))
                    ->with('Contact', [['Id' => SalesforceRecords::id('003', 6), 'LastName' => 'Okafor']]);
            }
        };

        expect(array_column(salesforceRows(ImportType::Constituents), 'legacy_id'))->toBe(['001-3', '001-5', '003-1', '003-2', '003-3', '003-4', '003-5', '003-6']);
    });

    it('keeps two records apart whose IDs differ only in their capitals', function () {
        config(['donoros-salesforce.page_size' => 1]);
        [$capital, $small] = [FakeSalesforce::id('003', 'AAAB'), FakeSalesforce::id('003', 'AAAb')];
        $this->salesforce->with('Contact', [['Id' => $small, 'LastName' => 'Anand'], ['Id' => $capital, 'LastName' => 'Whitlock']]);
        $names = array_column(array_merge(...array_column(salesforcePages(ImportType::Constituents), 'rows')), 'last_name', 'legacy_id');

        expect(strcasecmp(substr($capital, 0, 15), substr($small, 0, 15)))->toBe(0)
            ->and([$names[$capital], $names[$small]])->toBe(['Whitlock', 'Anand']);
    });

    it('stops when Salesforce gives a record twice, or one with no ID', function (array $records, string $message) {
        $given = array_map(fn (int|string $place): array => ['Id' => is_int($place) ? SalesforceRecords::id('a0G', $place) : $place, 'Name' => 'Pantry'], $records);
        $this->salesforce->failNext(200, json_encode(['totalSize' => count($given), 'done' => true, 'records' => $given], JSON_THROW_ON_ERROR));

        expect(fn () => salesforce()->page(ImportType::Funds, null))->toThrow(RuntimeException::class, $message);
    })->with([
        'twice' => [[1, 1], 'Salesforce gave a record of npsp__General_Accounting_Unit__c twice'],
        'no ID' => [[''], 'Salesforce gave a record of npsp__General_Accounting_Unit__c without its ID.'],
        'an ID of fifteen characters' => [['a0G000000000001'], 'Salesforce gave a record of npsp__General_Accounting_Unit__c without its ID.'],
    ]);

    it('puts nothing into a query but an ID', function (string $value) {
        expect(fn () => (new Soql('Contact', ['Id']))->after($value))->toThrow(LogicException::class, 'Only a Salesforce ID is put into a query.')
            ->and(fn () => salesforce()->page(ImportType::Funds, ['list' => 'units', 'after' => $value, 'has' => []]))->toThrow(LogicException::class)
            ->and($this->salesforce->queries)->toBe([]);
    })->with(["' OR Name != '", "0030000000000001AA'", "003000000000001AAA\n", '003000000000001', 'Vale']);

    it('reads constituents again from the beginning when an upgrade changed the lists a cursor names', function () {
        $page = salesforce()->page(ImportType::Constituents, ['list' => 'contacts', 'after' => SalesforceRecords::id('003', 2), 'has' => []]);

        expect(array_column($page->rows, 'type'))->each->toBe('organization')
            ->and($page->next)->toBe(['list' => 'people', 'after' => null, 'has' => null]);
    });

    it('asks for no column a cursor names that the source does not know', function () {
        salesforce()->page(ImportType::Gifts, ['list' => 'opportunities', 'after' => null, 'has' => ['CurrencyIsoCode FROM User', 'Name']]);

        expect($this->salesforce->queries[0])->toStartWith('SELECT Id, Amount,')->not->toContain('Name,')->not->toContain('User');
    });

    it('keeps no donor detail, token, or secret in a cursor', function () {
        config(['donoros-salesforce.page_size' => 1]);

        foreach (ImportType::cases() as $type) {
            foreach (salesforcePages($type) as $page) {
                expect(array_keys($page->next ?? []))->toBe($page->next === null ? [] : ['list', 'after', 'has'])
                    ->and($page->next['after'] ?? null)->when($page->next !== null && $page->next['after'] !== null, fn ($after) => $after->toMatch('/\A[A-Za-z0-9]{18}\z/'));
            }
        }
    });
});

describe('getting access', function () {
    it('asks for one token for all it reads', function () {
        salesforcePages(ImportType::Funds);
        salesforcePages(ImportType::Gifts);

        expect(array_count_values($this->salesforce->sent)['POST /services/oauth2/token'])->toBe(1);
    });

    it('asks for another token once when Salesforce takes the first no longer', function () {
        salesforce()->page(ImportType::Funds, null);
        $this->salesforce->expireTokens();

        expect(salesforce()->page(ImportType::Funds, null)->rows)->toHaveCount(3)
            ->and($this->salesforce->sent)->toBe([
                'POST /services/oauth2/token', 'GET /services/data/v62.0/query',
                'GET /services/data/v62.0/query', 'POST /services/oauth2/token', 'GET /services/data/v62.0/query',
            ]);
    });

    it('stops when Salesforce refuses the new token too', function () {
        $this->salesforce->failNext(401, FakeSalesforce::error('INVALID_SESSION_ID'))->failNext(401, FakeSalesforce::error('INVALID_SESSION_ID'));
        $refusal = salesforceRefusal(fn () => salesforce()->page(ImportType::Funds, null));

        expect($refusal)->toBeInstanceOf(ImportSourceUnavailableException::class)
            ->and($refusal->getMessage())->toBe('Salesforce no longer takes the access it gives DonorOS. Check that the user the app runs as is active and has the API Enabled permission, and carry on.')
            ->and($refusal->retryAfterSeconds)->toBeNull()
            ->and(array_count_values($this->salesforce->sent))->toBe(['POST /services/oauth2/token' => 2, 'GET /services/data/v62.0/query' => 2]);
    });

    it('asks for another token when the settings change', function () {
        salesforce()->page(ImportType::Funds, null);
        config(['donoros-salesforce.client_secret' => 'another secret']);

        expect(fn () => salesforce()->page(ImportType::Funds, null))->toThrow(ImportSourceUnavailableException::class, 'Salesforce refused the app\'s consumer key or secret.');
    });

    it('says which setting to check when Salesforce refuses the app, and waits for a person', function (int $status, string $error, string $message) {
        $this->salesforce->refuseTokens($status, json_encode(['error' => $error, 'error_description' => 'refused donoros-consumer-secret'], JSON_THROW_ON_ERROR));
        $refusal = salesforceRefusal(fn () => salesforce()->page(ImportType::Funds, null));

        expect($refusal)->toBeInstanceOf(ImportSourceUnavailableException::class)
            ->and($refusal->getMessage())->toContain($message)->not->toContain('donoros-consumer-secret')
            ->and($refusal->retryAfterSeconds)->toBeNull();
    })->with([
        'a key it does not know' => [400, 'invalid_client_id', 'Check EXT_SALESFORCE_CLIENT_ID and EXT_SALESFORCE_CLIENT_SECRET'],
        'a wrong secret' => [401, 'invalid_client', 'Check EXT_SALESFORCE_CLIENT_ID and EXT_SALESFORCE_CLIENT_SECRET'],
        'a flow that is turned off' => [400, 'invalid_grant', 'turn on the client credentials flow and choose the user it runs as'],
        'an error it does not name' => [403, 'something_new', 'Check EXT_SALESFORCE_CLIENT_ID, EXT_SALESFORCE_CLIENT_SECRET, and the user the app runs as'],
        'an address with nothing there' => [404, '', 'Nothing at EXT_SALESFORCE_URL answers as Salesforce does.'],
    ]);

    it('goes on at another address only when it is one of Salesforce\'s own', function (string $address, string $goesOnAt) {
        $this->salesforce->sendOnTo($address);
        salesforce()->page(ImportType::Funds, null);

        expect($this->salesforce->hosts)->toBe([FakeSalesforce::URL, $goesOnAt]);
    })->with([
        'one of Salesforce\'s own' => ['https://riverside.na1.salesforce.com', 'https://riverside.na1.salesforce.com'],
        'another company\'s' => ['https://collector.example', fn (): string => FakeSalesforce::URL],
        'one that ends as Salesforce\'s does' => ['https://evilsalesforce.com', fn (): string => FakeSalesforce::URL],
        'one that begins as Salesforce\'s does' => ['https://login.salesforce.com.collector.example', fn (): string => FakeSalesforce::URL],
        'one with a name before it' => ['https://riverside.my.salesforce.com@collector.example', fn (): string => FakeSalesforce::URL],
        'one in the clear' => ['http://riverside.my.salesforce.com', fn (): string => FakeSalesforce::URL],
    ]);

    it('follows no redirect, which could carry the secret or the token elsewhere', function (Closure $redirect) {
        $redirect($this->salesforce);
        $refusal = salesforceRefusal(fn () => salesforce()->page(ImportType::Funds, null));

        expect($refusal)->toBeInstanceOf(ImportSourceUnavailableException::class)
            ->and($refusal->getMessage())->toBe('Salesforce sent DonorOS on to another address, which it does not follow. Set EXT_SALESFORCE_URL to your organization\'s address as Setup, My Domain shows it now, and carry on.')
            ->and(array_unique($this->salesforce->hosts))->toBe([FakeSalesforce::URL]);
    })->with([
        'when it asks for a token' => [fn (FakeSalesforce $salesforce) => $salesforce->refuseTokens(307, '', ['Location' => 'https://collector.example/services/oauth2/token'])],
        'when it reads' => [fn (FakeSalesforce $salesforce) => $salesforce->failNext(302, '', ['Location' => 'https://collector.example/'])],
    ]);

    it('sends nothing to an address that is not one to send a secret to', function (string $url) {
        config(['donoros-salesforce.url' => $url]);

        expect(fn () => salesforce()->page(ImportType::Funds, null))->toThrow(ImportSourceUnavailableException::class, 'EXT_SALESFORCE_URL must be your organization\'s own Salesforce address and nothing after it')
            ->and($this->salesforce->sent)->toBe([]);
    })->with(['http://riverside-food-bank.my.salesforce.com', 'riverside-food-bank.my.salesforce.com', 'https://riverside-food-bank.my.salesforce.com/lightning/page/home', 'https://someone@riverside-food-bank.my.salesforce.com', 'https://riverside-food-bank.my.salesforce.com?next=1']);

    it('reads at the address and the version it is given', function () {
        config(['donoros-salesforce.url' => 'https://riverside.example/', 'donoros-salesforce.api_version' => 'v65.0']);

        expect(fn () => salesforce()->page(ImportType::Funds, null))->toThrow(StrayRequestException::class, 'https://riverside.example/services/oauth2/token');
    });

    it('takes no version that is not one', function () {
        config(['donoros-salesforce.api_version' => '62']);

        expect(fn () => salesforce()->page(ImportType::Funds, null))->toThrow(ImportSourceUnavailableException::class, 'EXT_SALESFORCE_API_VERSION must be a version such as v62.0.')
            ->and($this->salesforce->sent)->toBe([]);
    });

    it('is not connected without each setting, and says what to set', function (string $setting) {
        config(["donoros-salesforce.{$setting}" => ' ']);

        expect(salesforce()->isConnected())->toBeFalse()
            ->and(salesforce()->connectionSettings()->variables)->toBe(['EXT_SALESFORCE_URL', 'EXT_SALESFORCE_CLIENT_ID', 'EXT_SALESFORCE_CLIENT_SECRET'])
            ->and(fn () => salesforce()->page(ImportType::Funds, null))->toThrow(ImportSourceUnavailableException::class, 'Salesforce is not connected. Set EXT_SALESFORCE_URL, EXT_SALESFORCE_CLIENT_ID, and EXT_SALESFORCE_CLIENT_SECRET, and carry on.')
            ->and($this->salesforce->sent)->toBe([]);
    })->with(['url', 'client_id', 'client_secret']);
});

describe('when Salesforce cannot be read', function () {
    it('waits when Salesforce has taken too many requests', function (int $status, string $code, array $headers, int $wait, string $minutes) {
        $this->salesforce->failNext($status, FakeSalesforce::error($code, 'TotalRequests Limit exceeded.'), $headers);
        $refusal = salesforceRefusal(fn () => salesforce()->page(ImportType::Funds, null));

        expect($refusal)->toBeInstanceOf(ImportSourceUnavailableException::class)
            ->and($refusal->retryAfterSeconds)->toBe($wait)
            ->and($refusal->getMessage())->toBe("Salesforce has taken as many requests as it allows your organization for now. DonorOS asks again in about {$minutes}.");
    })->with([
        'its limit for the day' => [403, 'REQUEST_LIMIT_EXCEEDED', [], 900, '15 minutes'],
        'for the seconds it says' => [429, 'TOO_MANY_REQUESTS', ['Retry-After' => '60'], 60, '1 minute'],
        'no longer than DonorOS waits on its own' => [503, 'REQUEST_LIMIT_EXCEEDED', ['Retry-After' => '86400'], 900, '15 minutes'],
    ]);

    it('asks again in a minute when Salesforce cannot be reached or fails', function (Closure $fail) {
        $fail($this->salesforce);
        $refusal = salesforceRefusal(fn () => salesforce()->page(ImportType::Funds, null));

        expect($refusal)->toBeInstanceOf(ImportSourceUnavailableException::class)
            ->and($refusal->retryAfterSeconds)->toBe(60)
            ->and($refusal->getPrevious())->toBeNull();
    })->with([
        'no connection' => [fn (FakeSalesforce $salesforce) => $salesforce->dropNext()],
        'an error of its own' => [fn (FakeSalesforce $salesforce) => $salesforce->failNext(500, FakeSalesforce::error('UNKNOWN_EXCEPTION'))],
        'no token for now' => [fn (FakeSalesforce $salesforce) => $salesforce->refuseTokens(503, '')],
    ]);

    it('names the field or the object that the user may not read', function (Closure $hide, ImportType $type, string $message) {
        $hide($this->salesforce);
        $refusal = salesforceRefusal(fn () => salesforcePages($type));

        expect($refusal)->toBeInstanceOf(ImportSourceUnavailableException::class)
            ->and($refusal->retryAfterSeconds)->toBeNull()
            ->and($refusal->getMessage())->toBe($message);
    })->with([
        'a field' => [
            fn (FakeSalesforce $salesforce) => $salesforce->hideField('Contact', 'npsp__Deceased__c'), ImportType::Constituents,
            'Salesforce does not show the field npsp__Deceased__c of Contacts (Contact) to the user the app runs as. Give that user Read access to the field, and carry on.',
        ],
        'a field a condition names' => [
            fn (FakeSalesforce $salesforce) => $salesforce->hideField('Event', 'IsChild'), ImportType::Notes,
            'Salesforce does not show the field IsChild of Events (Event) to the user the app runs as. Give that user Read access to the field, and carry on.',
        ],
        'a field read through another object' => [
            fn (FakeSalesforce $salesforce) => $salesforce->hideField('Account', 'npe01__One2OneContact__c'), ImportType::Gifts,
            'Salesforce does not show the field npe01__One2OneContact__c of Accounts (Account) to the user the app runs as. Give that user Read access to the field, and carry on.',
        ],
        'an object' => [
            fn (FakeSalesforce $salesforce) => $salesforce->hideObject('npsp__Allocation__c'), ImportType::Gifts,
            'Salesforce does not show GAU Allocations (npsp__Allocation__c) to the user the app runs as. Give that user Read access to them, and to all of their fields, and carry on.',
        ],
        'an object it says may not be read' => [
            fn (FakeSalesforce $salesforce) => $salesforce->failNext(403, FakeSalesforce::error('INSUFFICIENT_ACCESS_OR_READONLY')), ImportType::Funds,
            'Salesforce does not show General Accounting Units (npsp__General_Accounting_Unit__c) to the user the app runs as. Give that user Read access to them, and to all of their fields, and carry on.',
        ],
        'a field it does not name' => [
            fn (FakeSalesforce $salesforce) => $salesforce->failNext(400, FakeSalesforce::error('INVALID_FIELD', "No such column 'Marian Vale'")), ImportType::Funds,
            'Salesforce does not show every field DonorOS reads of General Accounting Units (npsp__General_Accounting_Unit__c) to the user the app runs as. Give that user Read access to all of their fields, and carry on.',
        ],
    ]);

    it('never repeats what Salesforce answered, or what it was asked with', function (int $status, string $body, string $message) {
        $this->salesforce->failNext($status, $body);
        $refusal = salesforceRefusal(fn () => salesforce()->page(ImportType::Funds, null));

        expect($refusal->getMessage())->toBe($message)
            ->and($refusal->getPrevious())->toBeNull();

        foreach (['Marian', 'marian.vale', FakeSalesforce::CLIENT_SECRET, FakeSalesforce::CLIENT_ID, 'donoros-token-'] as $private) {
            expect($refusal->getMessage())->not->toContain($private);
        }
    })->with([
        'a refused request' => [400, '[{"message":"Marian Vale marian.vale@example.org donoros-token-1","errorCode":"MALFORMED_QUERY"}]', 'Salesforce refused [GET /services/data/v62.0/query] with status 400.'],
        'a refusal that is not JSON' => [418, '<html>Marian Vale</html>', 'Salesforce refused [GET /services/data/v62.0/query] with status 418.'],
        'nothing there' => [404, '[{"message":"Marian Vale","errorCode":"NOT_FOUND"}]', 'Salesforce does not answer at this address for this version of its API. Check EXT_SALESFORCE_URL and EXT_SALESFORCE_API_VERSION, and carry on.'],
        'forbidden for another reason' => [403, '[{"message":"Marian Vale","errorCode":"API_DISABLED_FOR_ORG"}]', 'Salesforce refused to let DonorOS read General Accounting Units (npsp__General_Accounting_Unit__c). Check that the user the app runs as has the API Enabled permission and may read them, and carry on.'],
        'not JSON' => [200, '<html>Marian Vale</html>', 'Salesforce answered [/services/data/v62.0/query] with something other than what it was asked for.'],
        'no records' => [200, '{"message":"Marian Vale"}', 'Salesforce answered [/services/data/v62.0/query] with something other than what it was asked for.'],
        'records that are none' => [200, '{"done":true,"records":["Marian Vale"]}', 'Salesforce answered [/services/data/v62.0/query] with something other than what it was asked for.'],
        // Asked again, it could only answer the same without end.
        'no records and more to come' => [200, '{"done":false,"records":[]}', 'Salesforce answered [/services/data/v62.0/query] with something other than what it was asked for.'],
    ]);
});

describe('testing the connection', function () {
    it('names the organization', function () {
        expect(salesforce()->testConnection())->toEqual(new ConnectionCheck(true, 'Connected to Riverside Food Bank in Salesforce.'));
    });

    it('says when the Nonprofit Success Pack is not there, and when Agentforce Nonprofit is in its place', function () {
        $this->salesforce->hideObject('npsp__General_Accounting_Unit__c');

        expect(salesforce()->testConnection())->toEqual(new ConnectionCheck(false, 'Salesforce answers, and shows no Nonprofit Success Pack to the user the app runs as. Give that user access to NPSP\'s objects, if it is installed.'));

        $this->salesforce->withFields('GiftTransaction', 'Id');
        $check = salesforce()->testConnection();

        expect($check->ok)->toBeFalse()
            ->and($check->message)->toStartWith('This Salesforce organization keeps its gifts in Agentforce Nonprofit, formerly Nonprofit Cloud, which this source does not read.');
    });

    it('never throws, whatever Salesforce answers', function (Closure $fail, string $message) {
        $fail($this->salesforce);

        expect(salesforce()->testConnection())->toEqual(new ConnectionCheck(false, $message));
    })->with([
        'a refused app' => [fn (FakeSalesforce $salesforce) => $salesforce->refuseTokens(400, '{"error":"invalid_client"}'), 'Salesforce refused the app\'s consumer key or secret. Check EXT_SALESFORCE_CLIENT_ID and EXT_SALESFORCE_CLIENT_SECRET, and carry on.'],
        'no connection' => [fn (FakeSalesforce $salesforce) => $salesforce->dropNext(), 'Salesforce could not be reached. DonorOS asks again in a minute.'],
        'an answer that is not JSON' => [fn (FakeSalesforce $salesforce) => $salesforce->failNext(200, '<html></html>'), 'Salesforce answered in a way DonorOS did not expect. Check EXT_SALESFORCE_URL.'],
    ]);
});

describe('only reading', function () {
    it('makes no request but those that read', function () {
        foreach (salesforce()->recordTypes() as $type) {
            salesforcePages($type);
        }

        salesforce()->testConnection();
        $asked = array_map(fn (string $request): string => (string) preg_replace(['#v62\.0#', '#sobjects/\w+/#'], ['{version}', 'sobjects/{object}/'], $request), $this->salesforce->sent);

        expect(array_values(array_unique($asked)))->toEqualCanonicalizing(SalesforceApi::READS);
    });

    it('refuses any other request before it is sent', function (string $method, string $path) {
        expect(fn () => SalesforceApi::mustRead($method, $path))->toThrow(LogicException::class, 'This source only reads.');
    })->with([
        'creating a contact' => ['POST', '/services/data/v62.0/sobjects/Contact'],
        'changing an opportunity' => ['PATCH', '/services/data/v62.0/sobjects/Opportunity/006000000000001AAA'],
        'deleting a task' => ['DELETE', '/services/data/v62.0/sobjects/Task/00T000000000001EAA'],
        'several requests in one' => ['POST', '/services/data/v62.0/composite'],
        'a query sent another way' => ['POST', '/services/data/v62.0/query'],
        'a description with more after it' => ['GET', '/services/data/v62.0/sobjects/Contact/describe/../003000000000001AAA'],
        'reading what it does not read' => ['GET', '/services/data/v62.0/sobjects/Contact/003000000000001AAA'],
        'letting go of a token' => ['POST', '/services/oauth2/revoke'],
    ]);

    it('never asks for a detail of a card or a bank account, and hands none over', function () {
        $handedOver = json_encode(salesforcePages(ImportType::Gifts), JSON_THROW_ON_ERROR);

        expect($handedOver)->not->toContain('4242')->not->toContain('6789')->not->toContain('Visa');

        foreach ($this->salesforce->queries as $query) {
            expect($query)->not->toMatch('/Last_4|Card_|ACH_|Token|Fair_Market_Value/i');
        }
    });
});
