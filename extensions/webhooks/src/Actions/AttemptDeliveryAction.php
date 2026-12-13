<?php

declare(strict_types=1);

namespace DonorOS\Webhooks\Actions;

use App\Contracts\Extensions\PublicDemo;
use App\Exceptions\InvariantViolationException;
use DonorOS\Webhooks\Enums\DeliveryStatus;
use DonorOS\Webhooks\Models\WebhookDelivery;
use DonorOS\Webhooks\Services\PayloadBuilder;
use DonorOS\Webhooks\Services\Signer;
use DonorOS\Webhooks\Services\UrlGuard;
use DonorOS\Webhooks\WebhooksExtension;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Makes one attempt to send a delivery, and records what came of it.
 *
 * An attempt is claimed by its number before the request is made, so it is
 * made once however many jobs ask for it. A response from 200 to 299
 * delivers it. Anything else is tried again later, a bounded number of
 * times. An address the guard refuses is not tried again.
 *
 * A public demo sends nothing. There, an attempt is recorded as simulated
 * and no request is made.
 */
final class AttemptDeliveryAction
{
    public function __construct(
        private readonly UrlGuard $guard,
        private readonly Signer $signer,
        private readonly PayloadBuilder $payloads,
        private readonly Repository $config,
        private readonly PublicDemo $demo,
    ) {}

    /**
     * @param  int  $attempt  The attempt to make, counted from one.
     * @return int|null The seconds to wait before the next attempt. Null when there is none to make.
     */
    public function handle(WebhookDelivery $delivery, int $attempt): ?int
    {
        $claimed = WebhookDelivery::query()
            ->whereKey($delivery->getKey())
            ->where('status', DeliveryStatus::Pending)
            ->where('attempts', $attempt - 1)
            ->update([
                'attempts' => $attempt,
                'last_attempt_at' => now(),
                'next_attempt_at' => null,
            ]);

        if ($claimed === 0) {
            return null;
        }

        $delivery->refresh();
        $endpoint = $delivery->endpoint;

        if (! $endpoint->is_active && ! $delivery->is_test) {
            return $this->failed($delivery, 'The endpoint was paused before this could be sent.', isFinal: true);
        }

        if ($this->demo->isEnabled()) {
            return $this->simulated($delivery);
        }

        try {
            $target = $this->guard->check($endpoint->url);
        } catch (InvariantViolationException $exception) {
            return $this->failed($delivery, $exception->getMessage(), isFinal: true);
        }

        $body = $this->payloads->body($endpoint, $delivery);
        $timestamp = now()->getTimestamp();
        $started = hrtime(true);

        $pin = $target->pin();

        try {
            $response = Http::withHeaders([
                'X-DonorOS-Event' => $delivery->event,
                'X-DonorOS-Delivery' => $delivery->uuid,
                'X-DonorOS-Timestamp' => (string) $timestamp,
                'X-DonorOS-Signature' => $this->signer->sign($endpoint->secret, $timestamp, $body),
            ])
                ->withUserAgent('DonorOS-Webhooks/'.WebhooksExtension::VERSION)
                ->timeout((int) $this->config->get('donoros-webhooks.timeout', 10))
                ->connectTimeout((int) $this->config->get('donoros-webhooks.connect_timeout', 5))
                ->withoutRedirecting()
                // The request goes to the addresses the guard saw, whatever
                // the host name resolves to by now.
                ->withOptions($pin === null ? [] : ['curl' => [CURLOPT_RESOLVE => [$pin]]])
                ->withBody($body, 'application/json')
                ->post($target->url);
        } catch (ConnectionException $exception) {
            return $this->failed(
                $delivery,
                'The receiver could not be reached. '.$exception->getMessage(),
                durationMs: $this->elapsed($started),
            );
        }

        $durationMs = $this->elapsed($started);

        if (! $response->successful()) {
            return $this->failed($delivery, "The receiver answered {$response->status()}.", $response->status(), $durationMs);
        }

        $delivery->forceFill([
            'status' => DeliveryStatus::Delivered,
            'response_status' => $response->status(),
            'duration_ms' => $durationMs,
            'error' => null,
            'delivered_at' => now(),
        ])->save();

        return null;
    }

    /**
     * Record a delivery that a public demo did not send: delivered, with
     * no response, because no request was made.
     */
    private function simulated(WebhookDelivery $delivery): null
    {
        $delivery->forceFill([
            'status' => DeliveryStatus::Delivered,
            'response_status' => null,
            'duration_ms' => null,
            'error' => null,
            'delivered_at' => now(),
        ])->save();

        return null;
    }

    /**
     * Record an attempt whose job stopped before it could say what
     * happened.
     *
     * @param  int  $attempt  The attempt the job was making.
     * @return int|null The seconds to wait before the next attempt. Null when there is none to make.
     */
    public function interrupted(WebhookDelivery $delivery, int $attempt): ?int
    {
        $delivery->refresh();

        $isUnrecorded = $delivery->status === DeliveryStatus::Pending
            && $delivery->attempts === $attempt
            && $delivery->next_attempt_at === null;

        return $isUnrecorded ? $this->failed($delivery, 'The attempt stopped before it finished.') : null;
    }

    /**
     * @return int|null The seconds to wait before the next attempt. Null when there is none to make.
     */
    private function failed(WebhookDelivery $delivery, string $error, ?int $status = null, ?int $durationMs = null, bool $isFinal = false): ?int
    {
        $delay = $isFinal || $delivery->attempts >= $this->maxAttempts() ? null : $this->backoff($delivery->attempts);

        $delivery->forceFill([
            'status' => $delay === null ? DeliveryStatus::Failed : DeliveryStatus::Pending,
            'response_status' => $status,
            'duration_ms' => $durationMs,
            'error' => Str::limit($error, 250),
            'next_attempt_at' => $delay === null ? null : now()->addSeconds($delay),
        ])->save();

        return $delay;
    }

    /**
     * The wait after the given attempt: the base, five times longer each
     * attempt, up to the longest wait allowed.
     */
    private function backoff(int $attempt): int
    {
        $base = max(1, (int) $this->config->get('donoros-webhooks.backoff_base', 60));
        $max = max($base, (int) $this->config->get('donoros-webhooks.backoff_max', 21_600));

        return (int) min($base * 5 ** max(0, $attempt - 1), $max);
    }

    private function maxAttempts(): int
    {
        return max(1, (int) $this->config->get('donoros-webhooks.max_attempts', 6));
    }

    private function elapsed(int|float $started): int
    {
        return (int) round((hrtime(true) - $started) / 1_000_000);
    }
}
