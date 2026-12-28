<?php

declare(strict_types=1);

namespace DonorOS\Bloomerang\Api;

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
 * Bloomerang's API, as far as a migration reads it, and no further.
 *
 * Only the requests in READS are made, and each is a GET. Anything else is
 * refused before it is sent: the key could change any record, and this
 * source changes none. An answer is read with every number as exact text,
 * and none of it is put in a message, in a log, or in an exception.
 */
final readonly class BloomerangApi
{
    /**
     * Every request this source makes. Each reads.
     *
     * @var list<string>
     */
    public const array READS = [
        'GET /funds',
        'GET /campaigns',
        'GET /constituents',
        'GET /emails',
        'GET /phones',
        'GET /transactions',
        'GET /softcredits',
        'GET /refunds',
        'GET /notes',
        'GET /interactions',
        'GET /database',
    ];

    /**
     * The most records Bloomerang gives to a request.
     */
    public const int MOST = 50;

    /**
     * The longest DonorOS waits on its own before asking again, in seconds.
     */
    private const int LONGEST_WAIT = 900;

    private const int WAIT_AFTER_AN_OUTAGE = 60;

    /**
     * A reset this large is a moment, in seconds since 1970. A smaller one
     * is the seconds until the limit is reset.
     */
    private const int RESET_IS_A_MOMENT = 1_000_000_000;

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
     * A page of a list, and how many records match it in all.
     *
     * @param  array<string, string|int|list<string>>  $query  A list of IDs is sent as Bloomerang takes one, separated by `|`.
     * @return array{list: list<array<mixed>>, total: int|null}
     *
     * @throws ImportSourceUnavailableException
     */
    public function list(string $path, int $skip, int $take, array $query = []): array
    {
        $answer = $this->send($path, [...$query, 'skip' => $skip, 'take' => min($take, self::MOST)]);

        $results = $answer['Results'] ?? null;
        $total = $answer['TotalFiltered'] ?? $answer['Total'] ?? null;

        if (! is_array($results) || ! array_is_list($results)) {
            throw $this->unreadable($path);
        }

        $records = [];

        foreach ($results as $record) {
            if (! is_array($record)) {
                throw $this->unreadable($path);
            }

            $records[] = $record;
        }

        return [
            'list' => $records,
            'total' => is_string($total) && ctype_digit($total) ? (int) $total : null,
        ];
    }

    /**
     * One record that is not part of a list, such as the database the key reads.
     *
     * @return array<mixed>
     *
     * @throws ImportSourceUnavailableException
     */
    public function one(string $path): array
    {
        return $this->send($path);
    }

    /**
     * @param  array<string, string|int|list<string>>  $query
     * @return array<mixed>
     *
     * @throws ImportSourceUnavailableException
     */
    private function send(string $path, array $query = []): array
    {
        self::mustRead('GET', $path);

        if ($this->apiKey === null) {
            throw new ImportSourceUnavailableException('Bloomerang is not connected. Set EXT_BLOOMERANG_API_KEY, and carry on.');
        }

        $values = array_map(fn (string|int|array $value): string|int => is_array($value) ? implode('|', $value) : $value, $query);
        $url = rtrim($this->apiUrl, '/').$path.($values === [] ? '' : '?'.http_build_query($values));

        try {
            // A redirect is not followed: the key would go wherever it led.
            $response = Http::withHeaders(['X-API-KEY' => $this->apiKey])
                ->acceptJson()
                ->withoutRedirecting()
                ->timeout($this->timeout)
                ->connectTimeout($this->connectTimeout)
                ->get($url);
        } catch (ConnectionException) {
            throw new ImportSourceUnavailableException('Bloomerang could not be reached. DonorOS asks again in a minute.', self::WAIT_AFTER_AN_OUTAGE);
        }

        $this->refuseFailure($path, $response);

        try {
            $answer = $this->json->read($response->body());
        } catch (JsonException) {
            // The reader's message may quote the answer, which is never repeated.
            throw $this->unreadable($path);
        }

        if (! is_array($answer)) {
            throw $this->unreadable($path);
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
        if (! in_array("{$method} {$path}", self::READS, true)) {
            throw new LogicException("[{$method} {$path}] is not a request Bloomerang is read with. This source only reads.");
        }
    }

    /**
     * @throws ImportSourceUnavailableException
     */
    private function refuseFailure(string $path, Response $response): void
    {
        $status = $response->status();

        if ($status === 429) {
            $wait = $this->waitAsked($response);
            $minutes = max(1, (int) ceil($wait / 60));

            throw new ImportSourceUnavailableException(
                "Bloomerang has taken as many requests as it allows for now. Reading carries on in about {$minutes} ".($minutes === 1 ? 'minute' : 'minutes').'.',
                min($wait, self::LONGEST_WAIT),
            );
        }

        if ($status === 401 || $status === 403) {
            throw new ImportSourceUnavailableException('Bloomerang refused the API key. Check EXT_BLOOMERANG_API_KEY, and carry on.');
        }

        if ($status >= 500) {
            throw new ImportSourceUnavailableException('Bloomerang answered with an error of its own. DonorOS asks again in a minute.', self::WAIT_AFTER_AN_OUTAGE);
        }

        if ($status >= 300) {
            // The answer may hold donor details: only the request and the status are told.
            throw new RuntimeException("Bloomerang refused [GET {$path}] with status {$status}.");
        }
    }

    /**
     * How long Bloomerang said to wait, in seconds: its Retry-After, or else
     * until its rate limit is reset, given as a moment or as seconds.
     */
    private function waitAsked(Response $response): int
    {
        $retryAfter = trim($response->header('Retry-After'));

        if (ctype_digit($retryAfter)) {
            return max(1, (int) $retryAfter);
        }

        $reset = trim($response->header('X-RateLimit-Reset'));

        if (ctype_digit($reset)) {
            $reset = (int) $reset;

            return max(1, $reset >= self::RESET_IS_A_MOMENT ? $reset - CarbonImmutable::now()->getTimestamp() : $reset);
        }

        return self::WAIT_AFTER_AN_OUTAGE;
    }

    private function unreadable(string $path): RuntimeException
    {
        return new RuntimeException("Bloomerang answered [GET {$path}] with something other than the records it was asked for.");
    }
}
