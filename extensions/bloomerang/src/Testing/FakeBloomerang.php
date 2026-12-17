<?php

declare(strict_types=1);

namespace DonorOS\Bloomerang\Testing;

use Closure;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use LogicException;

/**
 * Stands in for Bloomerang's API in a test. It holds the records a test
 * gives it and answers the lists the source reads, as Bloomerang's
 * published reference describes them: paged by skip and take, at most 50
 * at a time, filtered by lists of IDs separated by `|`, and sorted only as
 * each list allows. Every request is kept. A request it was not prepared
 * for fails the test, so nothing ever reaches the network and nothing is
 * ever sent that would change a record.
 *
 * An amount can be written into an answer as the exact number JSON
 * carries, such as `1.25E3`, with number().
 */
final class FakeBloomerang
{
    public const string API_KEY = 'donoros-bloomerang-key';

    public const string URL = 'https://api.bloomerang.co/v2';

    /**
     * How each list may be sorted, and what each may be filtered by, with
     * the field each filter reads.
     *
     * @var array<string, array{orderBy: list<string>, filters: array<string, string>}>
     */
    private const array LISTS = [
        'funds' => ['orderBy' => [], 'filters' => ['id' => 'Id']],
        'campaigns' => ['orderBy' => [], 'filters' => ['id' => 'Id']],
        'constituents' => ['orderBy' => ['Id', 'CreatedDate', 'LastModifiedDate'], 'filters' => ['id' => 'Id']],
        'emails' => ['orderBy' => [], 'filters' => ['id' => 'Id', 'constituent' => 'AccountId']],
        'phones' => ['orderBy' => [], 'filters' => ['id' => 'Id', 'constituent' => 'AccountId']],
        'transactions' => ['orderBy' => ['Amount', 'CreatedDate', 'Date', 'LastModifiedDate'], 'filters' => ['id' => 'Id', 'accountId' => 'AccountId']],
        'softcredits' => ['orderBy' => ['AccountId', 'CreatedDate', 'LastModifiedDate'], 'filters' => ['id' => 'Id', 'constituent' => 'AccountId']],
        'refunds' => ['orderBy' => ['CreatedDate', 'Date', 'LastModifiedDate'], 'filters' => ['id' => 'Id', 'transactionId' => 'TransactionId']],
        'notes' => ['orderBy' => ['CreatedDate', 'Date', 'LastModifiedDate'], 'filters' => ['id' => 'Id', 'constituent' => 'AccountId']],
        'interactions' => ['orderBy' => ['CreatedDate', 'Date', 'LastModifiedDate'], 'filters' => ['id' => 'Id', 'constituent' => 'AccountId']],
    ];

    private const string NUMBER = "\u{1}number:";

    /**
     * Every request made so far, as its method and path.
     *
     * @var list<string>
     */
    public array $sent = [];

    /**
     * The query of every request made so far, by its path.
     *
     * @var list<array{0: string, 1: array<string, string>}>
     */
    public array $queries = [];

    /**
     * Called before each list is answered: what changes in Bloomerang while
     * it is read.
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
     * @var array<string, list<array<string, mixed>>>
     */
    private array $records = [];

    /**
     * @var array<string, mixed>
     */
    private array $database = ['Id' => 'riverside', 'Name' => 'Riverside Food Bank', 'Flavor' => 'Customer'];

    private bool $refusesKey = false;

    /**
     * Give records created at one moment in a different order with each
     * request, as a database may that sorts by nothing else.
     */
    private bool $shufflesTies = false;

    private int $answered = 0;

    /**
     * Stand in for Bloomerang, connected with its key.
     */
    public static function install(): self
    {
        $fake = new self;

        config([
            'donoros-bloomerang.api_key' => self::API_KEY,
            'donoros-bloomerang.api_url' => self::URL,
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
     * Add records to a list, such as constituents or transactions.
     *
     * @param  list<array<string, mixed>>  $records
     */
    public function with(string $list, array $records): self
    {
        $this->records[$list] = [...$this->records[$list] ?? [], ...$records];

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
     * Delete a record, as a person might in Bloomerang while it is read.
     */
    public function delete(string $list, int $id): void
    {
        $this->records[$list] = array_values(array_filter($this->records[$list] ?? [], fn (array $record): bool => $record['Id'] !== $id));
    }

    public function shuffleTies(): self
    {
        $this->shufflesTies = true;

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

        $path = substr((string) parse_url($request->url(), PHP_URL_PATH), strlen((string) parse_url(self::URL, PHP_URL_PATH)));
        $this->sent[] = "{$request->method()} {$path}";

        $failure = array_shift($this->failures);

        if ($failure === 'offline') {
            return Http::failedConnection()($request);
        }

        if ($failure !== null) {
            return Http::response($failure['body'], $failure['status'], $failure['headers']);
        }

        if ($this->refusesKey || $request->header('X-API-KEY') !== [self::API_KEY]) {
            return Http::response('{"Message":"Authorization has been denied for this request."}', 401);
        }

        $list = ltrim($path, '/');

        if ($request->method() === 'GET' && $path === '/database') {
            return $this->json($this->database);
        }

        if ($request->method() === 'GET' && isset(self::LISTS[$list])) {
            return $this->list($request, $list);
        }

        throw new LogicException("No answer was prepared for [{$request->method()} {$path}]. Tests never call Bloomerang, and this source only reads.");
    }

    private function list(Request $request, string $list): PromiseInterface
    {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $parameters);
        $query = [];

        foreach ($parameters as $name => $value) {
            if (! is_string($name) || ! is_string($value)) {
                throw new LogicException("[{$list}] was sent a parameter it does not take.");
            }

            $query[$name] = $value;
        }

        $this->queries[] = [$list, $query];

        $skip = (int) ($query['skip'] ?? 0);
        $take = (int) ($query['take'] ?? 50);
        $orderBy = $query['orderBy'] ?? null;

        if ($take < 1 || $take > 50) {
            throw new LogicException("[{$list}] was asked for {$take} records. Bloomerang gives 1 to 50.");
        }

        if ($orderBy !== null && ! in_array($orderBy, self::LISTS[$list]['orderBy'], true)) {
            throw new LogicException("[{$list}] cannot be sorted by [{$orderBy}].");
        }

        $unknown = array_diff(array_keys($query), ['skip', 'take', 'orderBy', 'orderDirection', ...array_keys(self::LISTS[$list]['filters'])]);

        if ($unknown !== []) {
            throw new LogicException("[{$list}] takes no [".implode(', ', $unknown).'].');
        }

        if ($this->whileRead !== null) {
            ($this->whileRead)($this, $list, $skip);
        }

        $all = $this->records[$list] ?? [];
        $matching = $all;

        foreach (self::LISTS[$list]['filters'] as $filter => $field) {
            if (isset($query[$filter])) {
                $wanted = explode('|', $query[$filter]);
                $matching = array_values(array_filter($matching, fn (array $record): bool => in_array((string) ($record[$field] ?? ''), $wanted, true)));
            }
        }

        $matching = $this->sorted($matching, $orderBy, ($query['orderDirection'] ?? 'Asc') === 'Desc');
        $page = array_slice($matching, $skip, $take);

        return $this->json(['Total' => count($all), 'TotalFiltered' => count($matching), 'Start' => $skip, 'ResultCount' => count($page), 'Results' => $page]);
    }

    /**
     * @param  list<array<string, mixed>>  $records
     * @return list<array<string, mixed>>
     */
    private function sorted(array $records, ?string $orderBy, bool $descending): array
    {
        if ($orderBy === null) {
            return $records;
        }

        $this->answered++;
        $keyOf = fn (array $record): string => match ($orderBy) {
            'Id' => sprintf('%020d', $record['Id']),
            'CreatedDate' => (string) ($record['AuditTrail']['CreatedDate'] ?? ''),
            default => throw new LogicException("The fake does not sort by [{$orderBy}]."),
        };

        $placed = [];

        foreach ($records as $position => $record) {
            $placed[] = ['position' => $position, 'record' => $record];
        }

        usort($placed, function (array $a, array $b) use ($keyOf): int {
            $order = strcmp($keyOf($a['record']), $keyOf($b['record']));

            if ($order !== 0) {
                return $order;
            }

            // Records created together come in the order they were added, or, when ties are shuffled, the other way about on every other request.
            $tie = $a['position'] <=> $b['position'];

            return $this->shufflesTies && $this->answered % 2 === 0 ? -$tie : $tie;
        });

        $sorted = array_map(fn (array $place): array => $place['record'], $placed);

        return $descending ? array_reverse($sorted) : $sorted;
    }

    /**
     * @param  array<string, mixed>  $answer
     */
    private function json(array $answer): PromiseInterface
    {
        $json = json_encode($answer, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $json = (string) preg_replace('/"\\\\u0001number:([^"]+)"/', '$1', $json);

        return Http::response($json, 200, ['Content-Type' => 'application/json']);
    }
}
