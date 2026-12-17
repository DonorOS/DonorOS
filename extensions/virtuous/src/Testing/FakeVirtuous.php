<?php

declare(strict_types=1);

namespace DonorOS\Virtuous\Testing;

use Closure;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use LogicException;

/**
 * Stands in for Virtuous's API in a test. It holds the records a test gives
 * it and answers the queries and lookups the source makes, as Virtuous's
 * published reference describes them. Every request is kept. A request it
 * was not prepared for fails the test, so nothing ever reaches the network
 * and nothing is ever sent that would change a record.
 *
 * An amount can be written into an answer as the exact number JSON
 * carries, such as `1.25E3`, with number().
 */
final class FakeVirtuous
{
    public const string API_KEY = 'donoros-virtuous-key';

    public const string URL = 'https://api.virtuoussoftware.com';

    /**
     * What each query answers with, by its path: the kind of record, and
     * the field that holds a record's ID.
     */
    private const array QUERIES = [
        '/api/Project/Query' => ['projects', 'id'],
        '/api/Campaign/Query' => ['campaigns', 'campaignId'],
        '/api/Contact/Query/FullContact' => ['contacts', 'id'],
        '/api/Gift/Query/FullGift' => ['gifts', 'id'],
        '/api/ContactNote/Query' => ['notes', 'id'],
    ];

    private const string NUMBER = "\u{1}number:";

    /**
     * Every request made so far, as its method and path.
     *
     * @var list<string>
     */
    public array $sent = [];

    /**
     * The body of every query made so far.
     *
     * @var list<array<mixed>>
     */
    public array $bodies = [];

    /**
     * Called before each query is answered: what changes in Virtuous while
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
    private array $records = ['projects' => [], 'campaigns' => [], 'contacts' => [], 'gifts' => [], 'notes' => []];

    /**
     * @var array<string, array<string, mixed>>
     */
    private array $segments = [];

    /**
     * @var array<string, mixed>
     */
    private array $organization = ['organizationUserId' => 67890, 'organizationName' => 'Riverside Food Bank', 'isEnabled' => true];

    private bool $refusesKey = false;

    private bool $sorts = true;

    /**
     * Stand in for Virtuous, connected with its key.
     */
    public static function install(): self
    {
        $fake = new self;

        config([
            'donoros-virtuous.api_key' => self::API_KEY,
            'donoros-virtuous.api_url' => self::URL,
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
     * Add records of a kind: projects, campaigns, contacts, gifts, or notes.
     *
     * @param  list<array<string, mixed>>  $records
     */
    public function with(string $kind, array $records): self
    {
        $this->records[$kind] = [...$this->records[$kind] ?? [], ...$records];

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
     * @param  array<string, mixed>  $segment
     */
    public function withSegment(array $segment): self
    {
        $this->segments[(string) $segment['id']] = $segment;

        return $this;
    }

    /**
     * Delete a record, as a person might in Virtuous while it is read.
     */
    public function delete(string $kind, int $id): void
    {
        $idKey = $kind === 'campaigns' ? 'campaignId' : 'id';

        $this->records[$kind] = array_values(array_filter($this->records[$kind], fn (array $record): bool => $record[$idKey] !== $id));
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
     * Give records in the order they were added, not in order of their IDs.
     */
    public function unsorted(): self
    {
        $this->sorts = false;

        return $this;
    }

    /**
     * Refuse the key, as Virtuous does one it does not know.
     */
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
        $this->sent[] = "{$request->method()} {$path}";

        $failure = array_shift($this->failures);

        if ($failure === 'offline') {
            return Http::failedConnection()($request);
        }

        if ($failure !== null) {
            return Http::response($failure['body'], $failure['status'], $failure['headers']);
        }

        if ($this->refusesKey || $request->header('Authorization') !== ['Bearer '.self::API_KEY]) {
            return Http::response('{"message":"Authorization has been denied for this request."}', 401);
        }

        if ($request->method() === 'POST' && isset(self::QUERIES[$path])) {
            return $this->query($request, $path);
        }

        if ($request->method() === 'GET' && $path === '/api/Organization/Current') {
            return $this->json($this->organization);
        }

        if ($request->method() === 'GET' && preg_match('#^/api/Segment/(\d+)$#', $path, $match) === 1) {
            $segment = $this->segments[$match[1]] ?? null;

            return $segment === null ? Http::response('', 404) : $this->json($segment);
        }

        throw new LogicException("No answer was prepared for [{$request->method()} {$path}]. Tests never call Virtuous, and this source only reads.");
    }

    private function query(Request $request, string $path): PromiseInterface
    {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
        $skip = (int) ($query['skip'] ?? 0);
        $take = (int) ($query['take'] ?? 10);
        $body = $request->data();
        $this->bodies[] = $body;

        if (($body['sortBy'] ?? null) !== 'Id' || ($body['descending'] ?? null) !== false) {
            throw new LogicException("A query to [{$path}] was not sorted by ID, first to last. The source reads every kind in that order.");
        }

        [$kind, $idKey] = self::QUERIES[$path];

        if ($this->whileRead !== null) {
            ($this->whileRead)($this, $kind, $skip);
        }

        $records = $this->records[$kind];

        if ($this->sorts) {
            usort($records, fn (array $a, array $b): int => $a[$idKey] <=> $b[$idKey]);
        }

        return $this->json(['list' => array_slice($records, $skip, min($take, 1000)), 'total' => count($records)]);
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
