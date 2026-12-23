<?php

declare(strict_types=1);

namespace DonorOS\NeonCrm\Testing;

use Closure;
use DonorOS\NeonCrm\Api\NeonCrmApi;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use LogicException;

/**
 * Stands in for Neon CRM's API in a test. It holds the records a test gives
 * it and answers the requests the source makes, in the shapes Neon CRM's
 * published reference gives. Every request is kept. One it was not prepared
 * for fails the test, and so does a parameter the reference does not list:
 * nothing ever reaches the network, and nothing is ever sent that would
 * change a record.
 *
 * An amount can be written into an answer as the exact number JSON
 * carries, such as `1.25E3`, with number().
 */
final class FakeNeonCrm
{
    public const string ORG_ID = 'riverside';

    public const string API_KEY = 'donoros-neon-key';

    public const string URL = 'https://api.neoncrm.com/v2';

    /**
     * Each request that is answered, and the parameters its reference lists.
     */
    private const array REQUESTS = [
        'GET /properties/organizationProfile' => [],
        'GET /properties/funds' => [],
        'GET /campaigns' => [],
        'GET /campaigns/{id}' => [],
        'GET /accounts' => ['userType', 'currentPage', 'pageSize'],
        'GET /accounts/search/searchFields' => [],
        'GET /accounts/search/outputFields' => [],
        'POST /accounts/search' => [],
        'GET /accounts/{id}' => [],
        'GET /households/listHouseholds' => ['accountId', 'householdId'],
        'GET /payments/tenders' => [],
        'GET /recurring' => ['currentPage', 'pageSize'],
        'GET /softCredits' => ['currentPage', 'pageSize'],
        'GET /accounts/{id}/pledges' => ['currentPage', 'sortColumn', 'sortDirection'],
        'GET /pledges/{id}/pledgePayments' => [],
        'GET /accounts/{id}/donations' => ['currentPage', 'sortColumn', 'sortDirection'],
        'GET /donations/{id}' => [],
        'GET /activities/search/searchFields' => [],
        'GET /activities/search/outputFields' => [],
        'POST /activities/search' => [],
        'GET /activities/{id}' => [],
    ];

    private const string NUMBER = "\u{1}number:";

    /**
     * Every request made so far, as its method and path.
     *
     * @var list<string>
     */
    public array $sent = [];

    /**
     * The headers of every request made so far.
     *
     * @var list<array<string, list<string>>>
     */
    public array $headers = [];

    /**
     * The body of every search made so far.
     *
     * @var list<array<mixed>>
     */
    public array $searches = [];

    /**
     * How many of an account's pledges or donations are on a page.
     */
    public int $listSize = 20;

    /**
     * Whether IDs are compared as text in a search, and not as numbers.
     */
    public bool $comparesAsText = false;

    /**
     * Whether an account's list of donations gives them without their payments.
     */
    public bool $hidesPayments = false;

    /**
     * What Neon CRM calls an ID in its searches.
     *
     * @var array<string, string>
     */
    public array $idNames = ['accounts' => 'Account ID', 'activities' => 'Activity ID'];

    /**
     * Called before each request is answered: what changes in Neon CRM
     * while it is read.
     *
     * @var (Closure(self, string): void)|null
     */
    public ?Closure $whileRead = null;

    /**
     * What the next requests answer with in place of their records, in turn.
     *
     * @var list<array{status: int, headers: array<string, string>, body: string}|'offline'>
     */
    private array $failures = [];

    /**
     * What a request answers with whenever it is made, by its method and path.
     *
     * @var array<string, int>
     */
    private array $refusals = [];

    /**
     * @var array<string, list<array<string, mixed>>>
     */
    private array $records = [
        'funds' => [], 'campaigns' => [], 'individuals' => [], 'companies' => [], 'households' => [], 'tenders' => [], 'recurring' => [],
        'softCredits' => [], 'pledges' => [], 'pledgePayments' => [], 'donations' => [], 'activities' => [],
    ];

    /**
     * The account each merged account became part of.
     *
     * @var array<string, string>
     */
    private array $merged = [];

    /**
     * Stand in for Neon CRM, connected with its organization ID and key.
     */
    public static function install(): self
    {
        $fake = new self;

        config([
            'donoros-neon-crm.org_id' => self::ORG_ID,
            'donoros-neon-crm.api_key' => self::API_KEY,
            'donoros-neon-crm.api_url' => self::URL,
        ]);

        Http::preventStrayRequests();
        Http::fake(fn (Request $request): ?PromiseInterface => $fake->answer($request));

        return $fake;
    }

    /**
     * An amount as the number JSON carries, exactly as written here, rather
     * than as a string.
     */
    public static function number(string $written): string
    {
        return self::NUMBER.$written;
    }

    /**
     * Add records of a kind, each as Neon CRM gives it on its own.
     *
     * @param  list<array<string, mixed>>  $records
     */
    public function with(string $kind, array $records): self
    {
        $this->records[$kind] = [...$this->records[$kind], ...$records];

        return $this;
    }

    /**
     * Hold only these records of a kind.
     *
     * @param  list<array<string, mixed>>  $records
     */
    public function replace(string $kind, array $records): self
    {
        $this->records[$kind] = $records;

        return $this;
    }

    /**
     * Delete a record, as a person might in Neon CRM while it is read.
     */
    public function delete(string $kind, string $id): void
    {
        $this->records[$kind] = array_values(array_filter($this->records[$kind], fn (array $record): bool => ($record['id'] ?? $record['accountId']) !== $id));
    }

    /**
     * Merge an account into another. Neon CRM then answers for it with the
     * other, while a search may still find it.
     */
    public function merge(string $id, string $into): self
    {
        $this->merged[$id] = $into;

        return $this;
    }

    /**
     * Have the next requests fail, each in turn: with a status, its headers,
     * and a body, or by dropping the connection.
     *
     * @param  array<string, string>  $headers
     */
    public function failNext(int $status, array $headers = [], string $body = ''): self
    {
        $this->failures[] = ['status' => $status, 'headers' => $headers, 'body' => $body];

        return $this;
    }

    public function dropNext(): self
    {
        $this->failures[] = 'offline';

        return $this;
    }

    /**
     * Answer a request with a status whenever it is made.
     *
     * @param  string  $request  Its method and path, such as `GET /softCredits`.
     */
    public function refuse(string $request, int $status): self
    {
        $this->refusals[$request] = $status;

        return $this;
    }

    /**
     * How many requests were made to an endpoint.
     *
     * @param  string  $endpoint  As NeonCrmApi::READS names it.
     */
    public function countOf(string $endpoint): int
    {
        return count(array_keys($this->endpoints(), $endpoint, true));
    }

    /**
     * Every request made so far, as NeonCrmApi::READS names it.
     *
     * @return list<string>
     */
    public function endpoints(): array
    {
        return array_map(self::endpoint(...), $this->sent);
    }

    private static function endpoint(string $request): string
    {
        return (string) preg_replace('#/\d+(?=/|$)#', '/{id}', $request);
    }

    private function answer(Request $request): ?PromiseInterface
    {
        if (! str_starts_with($request->url(), self::URL.'/')) {
            return null;
        }

        $path = substr((string) strtok($request->url(), '?'), strlen(self::URL));
        $sent = "{$request->method()} {$path}";
        $endpoint = self::endpoint($sent);
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

        $this->sent[] = $sent;
        $this->headers[] = $request->headers();

        if (! isset(self::REQUESTS[$endpoint])) {
            throw new LogicException("No answer was prepared for [{$sent}]. Tests never call Neon CRM, and this source only reads.");
        }

        if (array_diff(array_keys($query), self::REQUESTS[$endpoint]) !== []) {
            throw new LogicException("[{$sent}] was asked with a parameter Neon CRM's reference does not list.");
        }

        if ($request->header('NEON-API-VERSION') !== [NeonCrmApi::VERSION]) {
            throw new LogicException("[{$sent}] did not say which version of the API it is written for.");
        }

        $failure = array_shift($this->failures);

        if ($failure === 'offline') {
            return Http::failedConnection()($request);
        }

        if ($failure !== null) {
            return Http::response($failure['body'], $failure['status'], $failure['headers']);
        }

        if ($request->header('Authorization') !== ['Basic '.base64_encode(self::ORG_ID.':'.self::API_KEY)]) {
            return Http::response('', 401);
        }

        if (isset($this->refusals[$sent])) {
            return Http::response('', $this->refusals[$sent]);
        }

        if ($this->whileRead !== null) {
            ($this->whileRead)($this, $sent);
        }

        $id = preg_match('#/(\d+)(?=/|$)#', $path, $match) === 1 ? $match[1] : '';

        return match ($endpoint) {
            'GET /properties/organizationProfile' => $this->json(['name' => 'Riverside Food Bank', 'orgId' => self::ORG_ID, 'appUrl' => 'https://riverside.example']),
            'GET /properties/funds' => $this->json($this->records['funds']),
            'GET /campaigns' => $this->json(array_map(fn (array $campaign): array => array_intersect_key($campaign, array_flip(['id', 'code', 'name', 'status'])), $this->records['campaigns'])),
            'GET /campaigns/{id}' => $this->one('campaigns', $id),
            'GET /accounts' => $this->accounts($query),
            'GET /accounts/{id}' => $this->account($id),
            'GET /households/listHouseholds' => $this->households($query),
            'GET /payments/tenders' => $this->json($this->records['tenders']),
            'GET /recurring' => $this->paged('recurringDonations', $this->records['recurring'], $query, (int) ($query['pageSize'] ?? 20)),
            'GET /softCredits' => $this->paged('softCredits', $this->records['softCredits'], $query, (int) ($query['pageSize'] ?? 20)),
            'GET /accounts/{id}/pledges' => $this->ofAccount('pledges', $id, $query),
            'GET /accounts/{id}/donations' => $this->ofAccount('donations', $id, $query),
            'GET /pledges/{id}/pledgePayments' => $this->json(array_values(array_filter($this->records['pledgePayments'], fn (array $payment): bool => $payment['pledgeId'] === $id))),
            'GET /donations/{id}' => $this->one('donations', $id),
            'GET /activities/{id}' => $this->one('activities', $id),
            'GET /accounts/search/searchFields', 'GET /activities/search/searchFields' => $this->json(['standardFields' => [
                ['fieldName' => 'Last Modified Date', 'operators' => ['EQUAL', 'GREATER_THAN', 'LESS_AND_EQUAL']],
                ['fieldName' => $this->idNames[explode('/', $path)[1]], 'operators' => ['EQUAL', 'NOT_EQUAL', 'LESS_THAN', 'GREATER_THAN', 'LESS_AND_EQUAL', 'GREATER_AND_EQUAL']],
            ], 'customFields' => []]),
            'GET /accounts/search/outputFields', 'GET /activities/search/outputFields' => $this->json(['standardFields' => ['Last Modified Date', $this->idNames[explode('/', $path)[1]]], 'customFields' => []]),
            'POST /accounts/search', 'POST /activities/search' => $this->search(explode('/', $path)[1], $request->data()),
        };
    }

    /**
     * @param  array<mixed>  $body
     */
    private function search(string $what, array $body): PromiseInterface
    {
        $this->searches[] = $body;
        $name = $this->idNames[$what];
        $criteria = $body['searchFields'][0] ?? [];
        $pagination = $body['pagination'] ?? [];

        if (count($body['searchFields'] ?? []) !== 1 || ($criteria['field'] ?? null) !== $name || ($body['outputFields'] ?? null) !== [$name]) {
            throw new LogicException("A search of the {$what} asked for something other than their IDs, by their IDs.");
        }

        if (($pagination['sortColumn'] ?? null) !== $name || ($pagination['sortDirection'] ?? null) !== 'ASC' || ($pagination['currentPage'] ?? null) !== 0 || ($pagination['pageSize'] ?? 0) > NeonCrmApi::MOST) {
            throw new LogicException("A search of the {$what} was not read from its first page in order of their IDs.");
        }

        $ids = $what === 'accounts'
            ? [...array_column($this->records['individuals'], 'accountId'), ...array_column($this->records['companies'], 'accountId')]
            : array_column($this->records['activities'], 'id');
        $value = $criteria['value'];
        $compare = $this->comparesAsText ? strcmp(...) : fn (string $a, string $b): int => (int) $a <=> (int) $b;

        $found = array_values(array_filter($ids, fn (string $id): bool => match ($criteria['operator']) {
            'GREATER_THAN' => $compare($id, $value) > 0,
            'LESS_AND_EQUAL' => $compare($id, $value) <= 0,
            default => throw new LogicException("A search of the {$what} used [{$criteria['operator']}], which this source has no use for."),
        }));

        sort($found, SORT_NUMERIC);

        return $this->paged('searchResults', array_map(fn (string $id): array => [$name => $id], $found), [], $pagination['pageSize']);
    }

    /**
     * @param  array<mixed>  $query
     */
    private function accounts(array $query): PromiseInterface
    {
        $kind = ['INDIVIDUAL' => 'individuals', 'COMPANY' => 'companies'][$query['userType'] ?? ''] ?? throw new LogicException('The list of accounts was asked for neither individuals nor companies.');

        return $this->paged('accounts', array_map(fn (array $account): array => ['accountId' => $account['accountId'], 'userType' => $query['userType']], $this->records[$kind]), $query, (int) $query['pageSize']);
    }

    private function account(string $id): PromiseInterface
    {
        $status = isset($this->merged[$id]) ? 222 : 200;
        $id = $this->merged[$id] ?? $id;

        foreach (['individuals' => 'individualAccount', 'companies' => 'companyAccount'] as $kind => $key) {
            foreach ($this->records[$kind] as $account) {
                if ($account['accountId'] === $id) {
                    return $this->json([$key => $account], $status);
                }
            }
        }

        return Http::response('', 404);
    }

    /**
     * @param  array<mixed>  $query
     */
    private function households(array $query): PromiseInterface
    {
        $households = array_values(array_filter(
            $this->records['households'],
            fn (array $household): bool => in_array($query['accountId'] ?? '', array_column($household['contacts'], 'accountId'), true),
        ));

        return $households === [] ? Http::response('', 404) : $this->json($households);
    }

    /**
     * @param  array<mixed>  $query
     */
    private function ofAccount(string $kind, string $accountId, array $query): PromiseInterface
    {
        if (($query['sortColumn'] ?? null) !== 'date' || ($query['sortDirection'] ?? null) !== 'ASC') {
            throw new LogicException("An account's {$kind} were not asked for in order of their dates.");
        }

        $isMerged = isset($this->merged[$accountId]);
        $accountId = $this->merged[$accountId] ?? $accountId;
        $records = array_values(array_filter($this->records[$kind], fn (array $record): bool => ($record['listedFor'] ?? $record['accountId']) === $accountId));

        usort($records, fn (array $a, array $b): int => [$a['date'], (int) $a['id']] <=> [$b['date'], (int) $b['id']]);

        $records = array_map(fn (array $record): array => array_diff_key($record, ['listedFor' => true, ...($this->hidesPayments ? ['payments' => true] : [])]), $records);

        return $this->paged($kind, $records, $query, $this->listSize, $isMerged ? 222 : 200);
    }

    private function one(string $kind, string $id): PromiseInterface
    {
        $record = array_find($this->records[$kind], fn (array $record): bool => $record['id'] === $id);

        return $record === null ? Http::response('', 404) : $this->json(array_diff_key($record, ['listedFor' => true]));
    }

    /**
     * @param  list<array<string, mixed>>  $records
     * @param  array<mixed>  $query
     */
    private function paged(string $key, array $records, array $query, int $size, int $status = 200): PromiseInterface
    {
        $page = (int) ($query['currentPage'] ?? 0);

        return $this->json([
            $key => array_slice($records, $page * $size, $size),
            'pagination' => ['currentPage' => $page, 'pageSize' => $size, 'totalPages' => (int) ceil(count($records) / $size), 'totalResults' => count($records)],
        ], $status);
    }

    /**
     * @param  array<mixed>  $answer
     */
    private function json(array $answer, int $status = 200): PromiseInterface
    {
        $json = json_encode($answer, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $json = (string) preg_replace('/"\\\\u0001number:([^"]+)"/', '$1', $json);

        return Http::response($json, $status, ['Content-Type' => 'application/json']);
    }
}
