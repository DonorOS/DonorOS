<?php

declare(strict_types=1);

namespace App\Services\Assistant\Drivers;

use App\Exceptions\AssistantUnavailableException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * How a driver sends one JSON request to its provider, and what each way it
 * can fail is called. A failure is logged by its status and kind alone: a
 * provider's own message can quote what it was sent.
 */
trait AsksOverHttp
{
    /**
     * Long enough for a considered answer, and short of the minute after
     * which many proxies give up on the page that is waiting for it.
     */
    private const int TIMEOUT_SECONDS = 55;

    abstract public function provider(): string;

    abstract public function label(): string;

    abstract public function model(): string;

    /**
     * @param  array<string, string>  $headers
     * @param  array<string, mixed>  $body
     *
     * @throws AssistantUnavailableException
     */
    private function ask(string $url, array $headers, array $body, string $keyVariable): Response
    {
        try {
            $response = $this->request($headers)->withBody(self::json($body), 'application/json')->post($url);
        } catch (ConnectionException) {
            throw new AssistantUnavailableException("{$this->label()} could not be reached, or took too long to answer.");
        }

        if (! $response->successful()) {
            throw $this->failure($response, $keyVariable);
        }

        return $response;
    }

    private function unreadable(): AssistantUnavailableException
    {
        return new AssistantUnavailableException("{$this->label()} sent an answer DonorOS could not read.");
    }

    /**
     * Written so that what is read and written again says the same.
     */
    private static function json(mixed $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /**
     * A redirect is not followed, so that the key goes nowhere else.
     *
     * @param  array<string, string>  $headers
     */
    private function request(array $headers): PendingRequest
    {
        return Http::withHeaders($headers)
            ->acceptJson()
            ->withoutRedirecting()
            ->connectTimeout(10)
            ->timeout(self::TIMEOUT_SECONDS);
    }

    private function failure(Response $response, string $keyVariable): AssistantUnavailableException
    {
        $status = $response->status();
        $kind = $response->json('error.type') ?? $response->json('error.code');
        $kind = is_string($kind) && preg_match('/^[a-z0-9_.-]{1,60}$/i', $kind) === 1 ? $kind : null;

        Log::warning('An AI provider refused the assistant\'s request.', [
            'provider' => $this->provider(),
            'model' => $this->model(),
            'status' => $status,
            'kind' => $kind,
        ]);

        $said = $response->json('error.message');
        $outOfCredit = $status === 402
            || in_array($kind, ['billing_error', 'insufficient_quota'], true)
            || (is_string($said) && str_contains(strtolower($said), 'credit balance'));

        return new AssistantUnavailableException(match (true) {
            $outOfCredit => "The organization's account with {$this->label()} has no credit left. An admin can add some there.",
            $status === 401, $status === 403 => "{$this->label()} did not accept the key in {$keyVariable}. An admin can check it.",
            $status === 404 => "{$this->label()} does not offer the model \"{$this->model()}\" to this account. An admin can check DONOROS_ASSISTANT_MODEL.",
            $status === 413 => 'This conversation has grown too long to send. Start a new one.',
            $status === 429 => "{$this->label()} is limiting requests just now. Wait a minute and try again.",
            $status >= 500 => "{$this->label()} is not answering just now. Try again in a minute.",
            default => "{$this->label()} would not take the request. Start a new conversation, and if it happens again, an admin can check the assistant's settings.",
        });
    }

    /**
     * A count a provider gave, or nothing where it gave none.
     */
    private static function count(mixed $value): int
    {
        return is_int($value) && $value > 0 ? $value : 0;
    }
}
