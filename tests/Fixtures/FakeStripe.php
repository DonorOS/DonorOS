<?php

declare(strict_types=1);

namespace Tests\Fixtures;

use Closure;
use LogicException;
use Stripe\ApiRequestor;
use Stripe\Exception\ApiConnectionException;
use Stripe\HttpClient\ClientInterface;
use Stripe\Util\CaseInsensitiveArray;

/**
 * Stands in for Stripe's API. Every request the application makes is kept,
 * and answered only with what a test prepared: a request nobody prepared
 * for fails the test, so nothing ever reaches the network.
 */
final class FakeStripe implements ClientInterface
{
    /** @var list<array{method: string, path: string, params: array<string, mixed>}> */
    public array $requests = [];

    /** @var array<string, array{array<string, mixed>|Closure|string, int}> */
    private array $responses = [];

    private bool $isOffline = false;

    /**
     * Put a new stand-in in place of the HTTP client Stripe's SDK uses.
     */
    public static function install(): self
    {
        $fake = new self;

        ApiRequestor::setHttpClient($fake);

        return $fake;
    }

    /**
     * Prepare the answer to a request, such as `GET /v1/charges/ch_1`.
     *
     * @param  array<string, mixed>|Closure(array<string, mixed>): array<string, mixed>  $body
     */
    public function respond(string $request, array|Closure $body, int $status = 200): self
    {
        $this->responses[$request] = [$body, $status];

        return $this;
    }

    /**
     * Answer a list request with these items.
     *
     * @param  array<string, mixed>  ...$items
     */
    public function respondWithList(string $request, array ...$items): self
    {
        return $this->respond($request, ['object' => 'list', 'data' => array_values($items), 'has_more' => false, 'url' => '/']);
    }

    /**
     * Answer a request with a body that is not JSON, as a proxy in the way
     * sometimes does.
     */
    public function respondWithText(string $request, string $body, int $status = 502): self
    {
        $this->responses[$request] = [$body, $status];

        return $this;
    }

    /**
     * Fail every request as if Stripe could not be reached.
     */
    public function goOffline(bool $isOffline = true): self
    {
        $this->isOffline = $isOffline;

        return $this;
    }

    /**
     * The requests made so far, such as `GET /v1/charges/ch_1`.
     *
     * @return list<string>
     */
    public function sent(): array
    {
        return array_map(fn (array $request): string => "{$request['method']} {$request['path']}", $this->requests);
    }

    /**
     * @param  string  $method
     * @param  string  $absUrl
     * @param  array<int, string>  $headers
     * @param  array<string, mixed>  $params
     * @param  bool  $hasFile
     * @param  string  $apiMode
     * @param  int|null  $maxNetworkRetries
     * @return array{string, int, CaseInsensitiveArray}
     */
    public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null): array
    {
        $request = strtoupper($method).' '.parse_url($absUrl, PHP_URL_PATH);
        $this->requests[] = ['method' => strtoupper($method), 'path' => (string) parse_url($absUrl, PHP_URL_PATH), 'params' => $params];

        if ($this->isOffline) {
            throw new ApiConnectionException('Could not connect to Stripe.');
        }

        if (! isset($this->responses[$request])) {
            throw new LogicException("No answer was prepared for the Stripe request [{$request}]. Tests never call Stripe.");
        }

        [$body, $status] = $this->responses[$request];

        return [
            is_string($body) ? $body : (string) json_encode($body instanceof Closure ? $body($params) : $body),
            $status,
            new CaseInsensitiveArray,
        ];
    }
}
