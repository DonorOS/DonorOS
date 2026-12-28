<?php

declare(strict_types=1);

namespace DonorOS\Virtuous\Api;

use App\Exceptions\ImportSourceUnavailableException;
use App\Services\Json\ExactJsonReader;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use JsonException;
use LogicException;
use RuntimeException;

/**
 * Virtuous's API, as far as a migration reads it, and no further.
 *
 * Only the requests in READS are made: queries that read a page of records,
 * and lookups that read one. Anything else is refused before it is sent.
 * An answer is read with every number as exact text, and none of it is put
 * in a message, in a log, or in an exception.
 */
final readonly class VirtuousApi
{
    /**
     * Every request this source makes. Each reads, and none changes a record
     * in Virtuous: the queries are posted because Virtuous takes a query's
     * conditions as a body.
     *
     * @var list<string>
     */
    public const array READS = [
        'POST /api/Project/Query',
        'POST /api/Campaign/Query',
        'POST /api/Contact/Query/FullContact',
        'POST /api/Gift/Query/FullGift',
        'POST /api/ContactNote/Query',
        'GET /api/Segment/{id}',
        'GET /api/Organization/Current',
    ];

    /**
     * The longest DonorOS waits on its own before asking again, in seconds.
     * Past it, a person carries on.
     */
    private const int LONGEST_WAIT = 900;

    private const int WAIT_AFTER_AN_OUTAGE = 60;

    public function __construct(
        private ExactJsonReader $json,
        private ?string $apiKey,
        private string $apiUrl,
        private int $timeout = 30,
        private int $connectTimeout = 10,
    ) {}

    public function isConnected(): bool
    {
        return $this->apiKey !== null;
    }

    /**
     * A page of a query's records, in order of their IDs.
     *
     * @param  array<string, mixed>  $body  The query's own settings, beside its order.
     * @return array{list: list<array<mixed>>, total: int|null}
     *
     * @throws ImportSourceUnavailableException
     */
    public function query(string $path, int $skip, int $take, array $body = []): array
    {
        $answer = $this->send('POST', $path, ['skip' => $skip, 'take' => $take], [
            'groups' => [],
            ...$body,
            'sortBy' => 'Id',
            'descending' => false,
        ]);

        $list = $answer['list'] ?? null;
        $total = $answer['total'] ?? null;

        if (! is_array($list) || ! array_is_list($list)) {
            throw $this->unreadable('POST', $path);
        }

        $records = [];

        foreach ($list as $record) {
            if (! is_array($record)) {
                throw $this->unreadable('POST', $path);
            }

            $records[] = $record;
        }

        return [
            'list' => $records,
            'total' => is_string($total) && ctype_digit($total) ? (int) $total : null,
        ];
    }

    /**
     * One record, or null when Virtuous has none at that address.
     *
     * @return array<mixed>|null
     *
     * @throws ImportSourceUnavailableException
     */
    public function find(string $path): ?array
    {
        return $this->send('GET', $path);
    }

    /**
     * @param  array<string, int>  $query
     * @param  array<string, mixed>|null  $body
     * @return array<mixed>|null
     *
     * @throws ImportSourceUnavailableException
     */
    private function send(string $method, string $path, array $query = [], ?array $body = null): ?array
    {
        self::mustRead($method, $path);

        if ($this->apiKey === null) {
            throw new ImportSourceUnavailableException('Virtuous is not connected. Set EXT_VIRTUOUS_API_KEY, and carry on.');
        }

        $url = rtrim($this->apiUrl, '/').$path.($query === [] ? '' : '?'.http_build_query($query));

        try {
            // A redirect is not followed: the request would go wherever it led.
            $request = Http::withToken($this->apiKey)
                ->acceptJson()
                ->withoutRedirecting()
                ->timeout($this->timeout)
                ->connectTimeout($this->connectTimeout);

            $response = $method === 'GET' ? $request->get($url) : $request->post($url, $body ?? []);
        } catch (ConnectionException) {
            throw new ImportSourceUnavailableException('Virtuous could not be reached. DonorOS asks again in a minute.', self::WAIT_AFTER_AN_OUTAGE);
        }

        if ($method === 'GET' && $response->status() === 404) {
            return null;
        }

        $this->refuseFailure($method, $path, $response);

        try {
            $answer = $this->json->read($response->body());
        } catch (JsonException) {
            // The reader's message may quote the answer, which is never repeated.
            throw $this->unreadable($method, $path);
        }

        if (! is_array($answer)) {
            throw $this->unreadable($method, $path);
        }

        return $answer;
    }

    /**
     * Whether a request is one this source makes. Any other is a mistake in
     * the source, and is refused before it is sent.
     *
     * @throws LogicException
     */
    public static function mustRead(string $method, string $path): void
    {
        $asked = $method.' '.(string) preg_replace('#/\d+$#', '/{id}', $path);

        if (! in_array($asked, self::READS, true)) {
            throw new LogicException("[{$method} {$path}] is not a request Virtuous is read with. This source only reads.");
        }
    }

    /**
     * @throws ImportSourceUnavailableException
     */
    private function refuseFailure(string $method, string $path, Response $response): void
    {
        $status = $response->status();

        if ($status === 429) {
            $wait = $this->waitAsked($response);
            $minutes = max(1, (int) ceil($wait / 60));

            throw new ImportSourceUnavailableException(
                "Virtuous has taken as many requests as it allows for now. Reading carries on in about {$minutes} ".($minutes === 1 ? 'minute' : 'minutes').'.',
                min($wait, self::LONGEST_WAIT),
            );
        }

        if ($status === 401 || $status === 403) {
            throw new ImportSourceUnavailableException('Virtuous refused the API key. Check EXT_VIRTUOUS_API_KEY and what the key may read, and carry on.');
        }

        if ($status >= 500) {
            throw new ImportSourceUnavailableException('Virtuous answered with an error of its own. DonorOS asks again in a minute.', self::WAIT_AFTER_AN_OUTAGE);
        }

        if ($status >= 300) {
            // The answer may hold donor details: only the request and the status are told.
            throw new RuntimeException("Virtuous refused [{$method} {$path}] with status {$status}.");
        }
    }

    /**
     * How long Virtuous said to wait, in seconds: its Retry-After, or else
     * the time its rate limit is reset.
     */
    private function waitAsked(Response $response): int
    {
        $retryAfter = trim($response->header('Retry-After'));

        if (ctype_digit($retryAfter)) {
            return max(1, (int) $retryAfter);
        }

        $reset = trim($response->header('X-RateLimit-Reset'));

        if (ctype_digit($reset)) {
            return max(1, (int) $reset - CarbonImmutable::now()->getTimestamp());
        }

        return self::WAIT_AFTER_AN_OUTAGE;
    }

    private function unreadable(string $method, string $path): RuntimeException
    {
        return new RuntimeException("Virtuous answered [{$method} {$path}] with something other than the records it was asked for.");
    }
}
