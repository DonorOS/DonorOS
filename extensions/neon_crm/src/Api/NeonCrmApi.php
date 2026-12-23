<?php

declare(strict_types=1);

namespace DonorOS\NeonCrm\Api;

use App\Exceptions\ImportSourceUnavailableException;
use App\Services\Json\ExactJsonReader;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use JsonException;
use LogicException;
use RuntimeException;

/**
 * Neon CRM's API, version 2, as far as a migration reads it, and no
 * further.
 *
 * Only the requests in READS are made. Each is a GET, or one of the two
 * searches, which Neon CRM takes as a POST and which change nothing.
 * Anything else is refused before it is sent. An answer is read with every
 * number as exact text, and none of it is put in a message, in a log, or in
 * an exception.
 */
final readonly class NeonCrmApi
{
    /**
     * Every request this source makes. Each reads.
     *
     * @var list<string>
     */
    public const array READS = [
        'GET /properties/organizationProfile',
        'GET /properties/funds',
        'GET /campaigns',
        'GET /campaigns/{id}',
        'GET /accounts',
        'GET /accounts/search/searchFields',
        'GET /accounts/search/outputFields',
        'POST /accounts/search',
        'GET /accounts/{id}',
        'GET /households/listHouseholds',
        'GET /payments/tenders',
        'GET /recurring',
        'GET /softCredits',
        'GET /accounts/{id}/pledges',
        'GET /pledges/{id}/pledgePayments',
        'GET /accounts/{id}/donations',
        'GET /donations/{id}',
        'GET /activities/search/searchFields',
        'GET /activities/search/outputFields',
        'POST /activities/search',
        'GET /activities/{id}',
    ];

    /**
     * The version of the API this source is written for, sent with every request.
     */
    public const string VERSION = '2.12';

    /**
     * The most records asked for at a time.
     */
    public const int MOST = 200;

    /**
     * The most requests Neon CRM takes at once for one of its endpoints.
     */
    public const int MOST_AT_ONCE = 5;

    /**
     * The longest DonorOS waits on its own before asking again, in seconds.
     */
    private const int LONGEST_WAIT = 900;

    private const int WAIT = 60;

    /**
     * @param  int  $atOnce  How many requests are made to one endpoint at once.
     */
    public function __construct(
        private ExactJsonReader $json,
        private ?string $orgId,
        private ?string $apiKey,
        private string $apiUrl,
        private int $atOnce = 3,
        private int $timeout = 30,
        private int $connectTimeout = 10,
    ) {}

    public function isConnected(): bool
    {
        return $this->orgId !== null && $this->apiKey !== null;
    }

    /**
     * @param  array<string, string|int>  $query
     *
     * @throws ImportSourceUnavailableException
     */
    public function get(string $path, array $query = []): Reply
    {
        return $this->mustBeThere($this->several([[$path, $query]])[0]);
    }

    /**
     * One of the searches. It is a POST that reads.
     *
     * @param  array<string, mixed>  $search
     *
     * @throws ImportSourceUnavailableException
     */
    public function search(string $path, array $search): Reply
    {
        $asked = self::mustRead('POST', $path);
        $this->mustBeConnected();

        try {
            $response = $this->signed(Http::createPendingRequest())->post($this->url($path), $search);
        } catch (ConnectionException) {
            throw $this->unreached();
        }

        return $this->mustBeThere($this->reply($asked, $response));
    }

    /**
     * Several requests, as many at once as one endpoint is asked for. An
     * answer that there is no such record is a reply that says it is gone.
     *
     * @template TKey of array-key
     *
     * @param  array<TKey, array{0: string, 1: array<string, string|int>}>  $requests  Each a path and its query.
     * @return array<TKey, Reply>
     *
     * @throws ImportSourceUnavailableException
     */
    public function several(array $requests): array
    {
        $asked = array_map(fn (array $request): string => self::mustRead('GET', $request[0]), $requests);
        $this->mustBeConnected();

        $replies = [];

        foreach (self::rounds($asked, $this->atOnce) as $round) {
            $responses = Http::pool(fn (Pool $pool): array => array_map(
                fn (int|string $key) => $this->signed($pool->as((string) $key))->get($this->url($requests[$key][0], $requests[$key][1])),
                $round,
            ));

            foreach ($round as $key) {
                $response = $responses[$key] ?? null;

                $replies[$key] = match (true) {
                    $response instanceof Response => $this->reply($asked[$key], $response),
                    $response instanceof ConnectionException, $response === null => throw $this->unreached(),
                    default => throw $response,
                };
            }
        }

        return $replies;
    }

    /**
     * Requests in rounds that are made together, with no more than so many
     * of a round for one endpoint.
     *
     * @template TKey of array-key
     *
     * @param  array<TKey, string>  $asked  The endpoint of each request.
     * @return list<list<TKey>>
     */
    public static function rounds(array $asked, int $atOnce): array
    {
        $made = [];
        $rounds = [];

        foreach ($asked as $key => $endpoint) {
            $made[$endpoint] = ($made[$endpoint] ?? 0) + 1;
            $rounds[intdiv($made[$endpoint] - 1, max(1, $atOnce))][] = $key;
        }

        ksort($rounds);

        return array_values($rounds);
    }

    /**
     * The request as READS names it. Any that is not there is a mistake in
     * the source, and is refused before it is sent.
     *
     * @throws LogicException
     */
    public static function mustRead(string $method, string $path): string
    {
        $asked = $method.' '.(string) preg_replace('#/\d+(?=/|$)#', '/{id}', $path);

        if (! in_array($asked, self::READS, true)) {
            throw new LogicException("[{$asked}] is not a request Neon CRM is read with. This source only reads.");
        }

        return $asked;
    }

    /**
     * @throws ImportSourceUnavailableException
     */
    private function mustBeConnected(): void
    {
        if (! $this->isConnected()) {
            throw new ImportSourceUnavailableException('Neon CRM is not connected. Set EXT_NEON_CRM_ORG_ID and EXT_NEON_CRM_API_KEY, and carry on.');
        }
    }

    private function mustBeThere(Reply $reply): Reply
    {
        return $reply->isGone() ? throw new RuntimeException("Neon CRM refused [{$reply->asked}] with status 404.") : $reply;
    }

    private function signed(PendingRequest $request): PendingRequest
    {
        return $request
            ->withBasicAuth((string) $this->orgId, (string) $this->apiKey)
            ->withHeaders(['NEON-API-VERSION' => self::VERSION])
            ->acceptJson()
            // A redirect could carry the key to another server.
            ->withoutRedirecting()
            ->timeout($this->timeout)
            ->connectTimeout($this->connectTimeout);
    }

    /**
     * @param  array<string, string|int>  $query
     */
    private function url(string $path, array $query = []): string
    {
        return rtrim($this->apiUrl, '/').$path.($query === [] ? '' : '?'.http_build_query($query));
    }

    /**
     * @throws ImportSourceUnavailableException
     */
    private function reply(string $asked, Response $response): Reply
    {
        if ($response->status() === 404) {
            return new Reply($asked, 404, []);
        }

        $this->refuseFailure($asked, $response);

        try {
            $body = $this->json->read($response->body());
        } catch (JsonException) {
            // The reader's message may quote the answer, which is never repeated.
            $body = null;
        }

        return is_array($body) ? new Reply($asked, $response->status(), $body) : throw Reply::unreadable($asked);
    }

    /**
     * @throws ImportSourceUnavailableException
     */
    private function refuseFailure(string $asked, Response $response): void
    {
        $status = $response->status();

        if ($status === 429) {
            $retryAfter = trim($response->header('Retry-After'));
            $wait = ctype_digit($retryAfter) ? max(1, (int) $retryAfter) : self::WAIT;
            $minutes = max(1, (int) ceil($wait / 60));

            throw new ImportSourceUnavailableException(
                "Neon CRM has taken as many requests as it allows for now. Reading carries on in about {$minutes} ".($minutes === 1 ? 'minute' : 'minutes').'.',
                min($wait, self::LONGEST_WAIT),
            );
        }

        if ($status === 401) {
            throw new ImportSourceUnavailableException('Neon CRM refused the organization ID or the API key. Check EXT_NEON_CRM_ORG_ID and EXT_NEON_CRM_API_KEY, and carry on.');
        }

        if ($status === 403) {
            throw new ImportSourceUnavailableException("Neon CRM did not allow [{$asked}]. An API key may read what its user may: give the user of EXT_NEON_CRM_API_KEY permission to read it in Neon CRM, and carry on.");
        }

        if ($status === 410) {
            throw new ImportSourceUnavailableException('Neon CRM no longer answers version '.self::VERSION.' of its API, which this extension is written for. A newer release of DonorOS is needed to read it.');
        }

        if ($status >= 500) {
            throw new ImportSourceUnavailableException('Neon CRM answered with an error of its own. DonorOS asks again in a minute.', self::WAIT);
        }

        if ($status >= 300) {
            // The answer may hold donor details: only the request and the status are told.
            throw new RuntimeException("Neon CRM refused [{$asked}] with status {$status}.");
        }
    }

    private function unreached(): ImportSourceUnavailableException
    {
        return new ImportSourceUnavailableException('Neon CRM could not be reached. DonorOS asks again in a minute.', self::WAIT);
    }
}
