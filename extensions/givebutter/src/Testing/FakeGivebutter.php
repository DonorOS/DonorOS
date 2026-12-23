<?php

declare(strict_types=1);

namespace DonorOS\Givebutter\Testing;

use Closure;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use LogicException;

/**
 * Stands in for Givebutter's API in a test. It holds the records a test
 * gives it and answers the lists the source reads, as Givebutter's
 * published reference describes them: paged by page and per_page, at most
 * 100 at a time, sorted only as each list allows, and wrapped with their
 * links and their total, except the households, which the reference shows
 * as nothing but the records. Every request is kept. A request the
 * reference does not allow, or that no answer was prepared for, fails the
 * test, so nothing ever reaches the network and nothing is ever sent that
 * would change a record.
 *
 * An amount can be written into an answer as the exact number JSON
 * carries, such as `1.25E3`, with number().
 */
final class FakeGivebutter
{
    public const string API_KEY = 'donoros-givebutter-key';

    public const string URL = 'https://api.givebutter.com';

    /**
     * Each list by its path: the name its records are kept under, the query
     * parameters the reference gives it beside page and per_page, and what
     * it may be sorted by.
     *
     * @var array<string, array{list: string, parameters: list<string>, sorts: list<string>}>
     */
    private const array LISTS = [
        '/v1/funds' => ['list' => 'funds', 'parameters' => [], 'sorts' => []],
        '/v1/campaigns' => ['list' => 'campaigns', 'parameters' => ['public', 'scope'], 'sorts' => []],
        '/v1/households' => ['list' => 'households', 'parameters' => ['headContactId', 'contacts', 'query'], 'sorts' => []],
        '/v1/households/{household}/contacts' => ['list' => 'members', 'parameters' => [], 'sorts' => []],
        '/v1/contacts' => [
            'list' => 'contacts',
            'parameters' => [
                'type', 'createdAfter', 'createdBefore', 'updatedAfter', 'updatedBefore', 'totalContributionsMin', 'totalContributionsMax',
                'recurringContributionsMin', 'recurringContributionsMax', 'tags', 'email', 'primaryEmail', 'firstName', 'lastName',
            ],
            'sorts' => ['name_or_company', 'primary_email', 'point_of_contact', 'created_at', 'total_contributions', 'recurring_contributions', 'last_donation_amount'],
        ],
        '/v1/contacts/{contact}/activities' => ['list' => 'activities', 'parameters' => ['type'], 'sorts' => []],
        '/v1/transactions' => [
            'list' => 'transactions',
            'parameters' => [
                'transactedAfter', 'transactedBefore', 'createdAfter', 'createdBefore', 'updatedAfter', 'updatedBefore', 'checkDepositedAfter',
                'checkDepositedBefore', 'contacts', 'method', 'scope',
            ],
            'sorts' => ['amount', 'transacted_at', 'created_at', 'contact_name'],
        ],
    ];

    private const string NUMBER = "\u{1}number:";

    /**
     * Every request made so far, as its method and the path the reference
     * names it by.
     *
     * @var list<string>
     */
    public array $sent = [];

    /**
     * The path and the query of every list asked for so far.
     *
     * @var list<array{0: string, 1: array<string, string>}>
     */
    public array $queries = [];

    /**
     * Called before each list is answered, with its name and the page asked
     * for: what changes in Givebutter while it is read.
     *
     * @var (Closure(self, string, int): void)|null
     */
    public ?Closure $whileRead = null;

    /**
     * What the next requests answer with in place of their records, in turn.
     *
     * @var list<array{status: int, headers: array<string, string>, body: string}|'offline'>
     */
    private array $failures = [];

    /**
     * The status each of these paths always answers with.
     *
     * @var array<string, int>
     */
    private array $refused = [];

    /**
     * The records of each list. Those that belong to one record are kept
     * under the list's name and that record's ID, such as `activities:501`.
     *
     * @var array<string, list<array<string, mixed>>>
     */
    private array $records = [];

    private bool $refusesKey = false;

    private bool $wrapsHouseholds = false;

    private bool $pagesHouseholds = true;

    /**
     * Stand in for Givebutter, connected with its key.
     */
    public static function install(): self
    {
        $fake = new self;

        config([
            'donoros-givebutter.api_key' => self::API_KEY,
            'donoros-givebutter.api_url' => self::URL,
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
     * Add records to a list, after those it holds.
     *
     * @param  list<array<string, mixed>>  $records
     */
    public function with(string $list, array $records): self
    {
        $this->records[$list] = [...$this->records[$list] ?? [], ...$records];

        return $this;
    }

    /**
     * Add a record at the front of a list, as a list that gives its newest
     * first would.
     *
     * @param  array<string, mixed>  $record
     */
    public function atTheFront(string $list, array $record): self
    {
        $this->records[$list] = [$record, ...$this->records[$list] ?? []];

        return $this;
    }

    /**
     * Hold only these records in a list.
     *
     * @param  list<array<string, mixed>>  $records
     */
    public function replace(string $list, array $records): self
    {
        $this->records[$list] = $records;

        return $this;
    }

    /**
     * Delete a record, as a person might in Givebutter while it is read.
     */
    public function delete(string $list, string|int $id): self
    {
        $this->records[$list] = array_values(array_filter($this->records[$list] ?? [], fn (array $record): bool => $record['id'] !== $id));

        return $this;
    }

    /**
     * Give the households wrapped with their links and their total, as every
     * other list is.
     */
    public function wrapHouseholds(): self
    {
        $this->wrapsHouseholds = true;

        return $this;
    }

    /**
     * Give every household at once, whatever page is asked for: the
     * reference shows nothing in their answer that would say otherwise.
     */
    public function householdsAllAtOnce(): self
    {
        $this->pagesHouseholds = false;

        return $this;
    }

    /**
     * Give each household without its contacts, which the reference allows,
     * and hold them in the household's own list instead.
     */
    public function householdsWithoutContacts(): self
    {
        foreach ($this->records['households'] ?? [] as $index => $household) {
            $contacts = $household['contacts'] ?? [];
            unset($household['contacts']);

            if (is_array($contacts)) {
                $this->records["members:{$household['id']}"] = array_values(array_filter($contacts, is_array(...)));
            }

            $this->records['households'][$index] = $household;
        }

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
     * Always answer a path, such as `/v1/contacts/503/activities`, with a
     * status.
     */
    public function refuse(string $path, int $status): self
    {
        $this->refused[$path] = $status;

        return $this;
    }

    public function refuseKey(): self
    {
        $this->refusesKey = true;

        return $this;
    }

    private function answer(Request $request): ?PromiseInterface
    {
        if (! str_starts_with($request->url(), self::URL.'/')) {
            return null;
        }

        $path = (string) parse_url($request->url(), PHP_URL_PATH);
        [$named, $of] = $this->named($path);
        $this->sent[] = "{$request->method()} {$named}";

        if ($request->method() !== 'GET' || ! isset(self::LISTS[$named])) {
            throw new LogicException("No answer was prepared for [{$request->method()} {$path}]. Tests never call Givebutter, and this source only reads.");
        }

        $failure = array_shift($this->failures);

        if ($failure === 'offline') {
            return Http::failedConnection()($request);
        }

        if ($failure !== null) {
            return Http::response($failure['body'], $failure['status'], $failure['headers']);
        }

        if ($this->refusesKey || $request->header('Authorization') !== ['Bearer '.self::API_KEY]) {
            return Http::response('{"message":"Unauthenticated."}', 401);
        }

        if (isset($this->refused[$path])) {
            return Http::response('{"message":"This action is unauthorized."}', $this->refused[$path]);
        }

        return $this->list($request, $named, $of);
    }

    /**
     * The path as the reference names it, and the ID in it.
     *
     * @return array{0: string, 1: string|null}
     */
    private function named(string $path): array
    {
        foreach (array_keys(self::LISTS) as $named) {
            if (preg_match('#^'.preg_replace('/\\\\\{[a-z]+\\\\\}/', '([^/]+)', preg_quote($named, '#')).'$#', $path, $match) === 1) {
                return [$named, $match[1] ?? null];
            }
        }

        return [$path, null];
    }

    private function list(Request $request, string $path, ?string $of): PromiseInterface
    {
        ['list' => $list, 'parameters' => $parameters, 'sorts' => $sorts] = self::LISTS[$path];

        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $sent);
        $query = [];

        foreach ($sent as $name => $value) {
            if (! is_string($value) || ! in_array($name, [...$parameters, 'page', 'per_page', ...($sorts === [] ? [] : ['sortBy', 'sortByDesc'])], true)) {
                throw new LogicException("[{$path}] takes no [{$name}].");
            }

            $query[$name] = $value;
        }

        $this->queries[] = [$path, $query];

        $page = (int) ($query['page'] ?? 1);
        $perPage = (int) ($query['per_page'] ?? 20);

        if ($page < 1 || $perPage < 1 || $perPage > 100) {
            throw new LogicException("[{$path}] was asked for page {$page} of {$perPage} records. Givebutter counts pages from 1, and gives at most 100 records.");
        }

        foreach (['sortBy', 'sortByDesc'] as $sort) {
            if (isset($query[$sort]) && ! in_array($query[$sort], $sorts, true)) {
                throw new LogicException("[{$path}] cannot be sorted by [{$query[$sort]}].");
            }
        }

        $filters = array_intersect(array_keys($query), $parameters);

        if ($filters !== []) {
            throw new LogicException('The fake does not filter by ['.implode(', ', $filters).'].');
        }

        if ($this->whileRead !== null) {
            ($this->whileRead)($this, $list, $page);
        }

        $all = $this->sorted($this->records[$of === null ? $list : "{$list}:{$of}"] ?? [], $query);
        $records = array_slice($all, ($page - 1) * $perPage, $perPage);

        if ($list === 'households' && ! $this->wrapsHouseholds) {
            return $this->json($this->pagesHouseholds ? $records : $all);
        }

        $last = max(1, (int) ceil(count($all) / $perPage));
        $address = fn (int $number): string => self::URL.$path.'?page='.$number;
        $from = $records === [] ? null : ($page - 1) * $perPage + 1;

        return $this->json([
            'data' => $records,
            'links' => ['first' => $address(1), 'last' => $address($last), 'prev' => $page > 1 ? $address($page - 1) : null, 'next' => $page < $last ? $address($page + 1) : null],
            'meta' => [
                'current_page' => $page, 'from' => $from, 'last_page' => $last, 'links' => [], 'path' => self::URL.$path, 'per_page' => $perPage,
                'to' => $from === null ? null : $from + count($records) - 1, 'total' => count($all),
            ],
        ]);
    }

    /**
     * The records in the order asked for, or, asked for none, as they are
     * held.
     *
     * @param  list<array<string, mixed>>  $records
     * @param  array<string, string>  $query
     * @return list<array<string, mixed>>
     */
    private function sorted(array $records, array $query): array
    {
        $by = $query['sortBy'] ?? $query['sortByDesc'] ?? null;

        if ($by === null) {
            return $records;
        }

        if ($by !== 'created_at') {
            throw new LogicException("The fake does not sort by [{$by}].");
        }

        usort($records, fn (array $a, array $b): int => strcmp((string) $a['created_at'], (string) $b['created_at']));

        return isset($query['sortBy']) ? $records : array_reverse($records);
    }

    /**
     * @param  array<mixed>  $answer
     */
    private function json(array $answer): PromiseInterface
    {
        $json = json_encode($answer, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $json = (string) preg_replace('/"\\\\u0001number:([^"]+)"/', '$1', $json);

        return Http::response($json, 200, ['Content-Type' => 'application/json']);
    }
}
