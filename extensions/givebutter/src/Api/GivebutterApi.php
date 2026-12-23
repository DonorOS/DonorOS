<?php

declare(strict_types=1);

namespace DonorOS\Givebutter\Api;

use App\Exceptions\ImportSourceUnavailableException;
use App\Services\Json\ExactJsonReader;
use DonorOS\Givebutter\Mapping\Record;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use JsonException;
use LogicException;
use RuntimeException;

/**
 * Givebutter's API, as far as a migration reads it, and no further.
 *
 * Only the requests in READS are made, and each is a GET. Anything else is
 * refused before it is sent: the key could change records, and this source
 * changes none. An answer is read with every number as exact text, and none
 * of it is put in a message, in a log, or in an exception.
 */
final readonly class GivebutterApi
{
    /**
     * Every request this source makes. Each reads.
     *
     * @var list<string>
     */
    public const array READS = [
        'GET /v1/funds',
        'GET /v1/campaigns',
        'GET /v1/households',
        'GET /v1/households/{household}/contacts',
        'GET /v1/contacts',
        'GET /v1/contacts/{contact}/activities',
        'GET /v1/transactions',
    ];

    /**
     * The most records Givebutter gives to a request.
     */
    public const int MOST = 100;

    /**
     * The longest DonorOS waits on its own before asking again, in seconds.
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
     * A page of a list.
     *
     * Givebutter's reference wraps a page with its links and its total, for
     * every list but the households, which it shows as nothing but the
     * records. Either is read.
     *
     * @param  string  $path  The list, as READS names it.
     * @param  array<string, string>  $query
     * @param  string|null  $of  The ID of the record the list belongs to, for a path that names one.
     *
     * @throws ImportSourceUnavailableException
     * @throws ListNotGiven When Givebutter does not give the list of that one record.
     */
    public function list(string $path, int $page, int $perPage, array $query = [], ?string $of = null): Page
    {
        $answer = $this->send($path, $of, [...$query, 'page' => $page, 'per_page' => max(1, min($perPage, self::MOST))]);

        if (array_is_list($answer) && $path === '/v1/households') {
            return new Page($this->records($path, $answer));
        }

        $records = $this->records($path, $answer['data'] ?? null);
        $meta = new Record(is_array($answer['meta'] ?? null) ? $answer['meta'] : []);
        $links = is_array($answer['links'] ?? null) ? $answer['links'] : [];
        $last = $meta->text('last_page');
        $total = $meta->text('total');

        return new Page(
            records: $records,
            total: ctype_digit($total) ? (int) $total : null,
            isLast: match (true) {
                $records === [] => true,
                // The address in it is never followed: the key is sent to the address in the settings alone.
                array_key_exists('next', $links) => $links['next'] === null,
                ctype_digit($last) => $page >= (int) $last,
                default => null,
            },
        );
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
            throw new LogicException("[{$method} {$path}] is not a request Givebutter is read with. This source only reads.");
        }
    }

    /**
     * That the key may not read what a migration reads.
     */
    public static function notAllowed(): ImportSourceUnavailableException
    {
        return new ImportSourceUnavailableException('Givebutter does not let the API key read everything a migration reads. Check what the key in EXT_GIVEBUTTER_API_KEY is allowed to do, and carry on.');
    }

    /**
     * @param  array<string, string|int>  $query
     * @return array<mixed>
     *
     * @throws ImportSourceUnavailableException
     * @throws ListNotGiven
     */
    private function send(string $path, ?string $of, array $query): array
    {
        self::mustRead('GET', $path);

        if ($this->apiKey === null) {
            throw new ImportSourceUnavailableException('Givebutter is not connected. Set EXT_GIVEBUTTER_API_KEY, and carry on.');
        }

        try {
            $response = Http::withToken($this->apiKey)
                ->acceptJson()
                ->withoutRedirecting()
                ->timeout($this->timeout)
                ->connectTimeout($this->connectTimeout)
                ->get(rtrim($this->apiUrl, '/').$this->address($path, $of).'?'.http_build_query($query));
        } catch (ConnectionException) {
            throw new ImportSourceUnavailableException('Givebutter could not be reached. DonorOS asks again in a minute.', self::WAIT_AFTER_AN_OUTAGE);
        }

        $this->refuseFailure($path, $of, $response);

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
     * A path with the record it names filled in.
     */
    private function address(string $path, ?string $of): string
    {
        $namesOne = str_contains($path, '{');

        // An ID goes into the address as it is, so it may be nothing but an ID.
        if ($namesOne !== ($of !== null) || ($of !== null && ! Record::isId($of))) {
            throw new LogicException("[GET {$path}] was not asked about one record by its ID.");
        }

        return (string) preg_replace('/\{[a-z]+\}/', (string) $of, $path);
    }

    /**
     * @throws ImportSourceUnavailableException
     * @throws ListNotGiven
     */
    private function refuseFailure(string $path, ?string $of, Response $response): void
    {
        $status = $response->status();

        if ($status === 429) {
            $wait = $this->waitAsked($response);
            $minutes = max(1, (int) ceil($wait / 60));

            throw new ImportSourceUnavailableException(
                "Givebutter has taken as many requests as it allows for now. Reading carries on in about {$minutes} ".($minutes === 1 ? 'minute' : 'minutes').'.',
                min($wait, self::LONGEST_WAIT),
            );
        }

        if ($status === 401) {
            throw new ImportSourceUnavailableException('Givebutter refused the API key. Check EXT_GIVEBUTTER_API_KEY, and carry on.');
        }

        // Givebutter answers so for a record that was archived or deleted, as well as for a key that may not read.
        if ($of !== null && ($status === 403 || $status === 404)) {
            throw new ListNotGiven($path, $status);
        }

        if ($status === 403) {
            throw self::notAllowed();
        }

        if ($status >= 500) {
            throw new ImportSourceUnavailableException('Givebutter answered with an error of its own. DonorOS asks again in a minute.', self::WAIT_AFTER_AN_OUTAGE);
        }

        if ($status >= 300) {
            // The answer may hold donor details: only the request and the status are told.
            throw new RuntimeException("Givebutter refused [GET {$path}] with status {$status}.");
        }
    }

    /**
     * How long Givebutter said to wait, in seconds.
     */
    private function waitAsked(Response $response): int
    {
        $retryAfter = trim($response->header('Retry-After'));

        return ctype_digit($retryAfter) ? max(1, (int) $retryAfter) : self::WAIT_AFTER_AN_OUTAGE;
    }

    /**
     * @return list<Record>
     */
    private function records(string $path, mixed $list): array
    {
        if (! is_array($list) || ! array_is_list($list)) {
            throw $this->unreadable($path);
        }

        $records = [];

        foreach ($list as $record) {
            if (! is_array($record)) {
                throw $this->unreadable($path);
            }

            $records[] = new Record($record);
        }

        return $records;
    }

    private function unreadable(string $path): RuntimeException
    {
        return new RuntimeException("Givebutter answered [GET {$path}] with something other than the records it was asked for.");
    }
}
