<?php

declare(strict_types=1);

namespace DonorOS\Webhooks\Jobs;

use DonorOS\Webhooks\Actions\AttemptDeliveryAction;
use DonorOS\Webhooks\Models\WebhookDelivery;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Makes one attempt to send a delivery, and queues the next attempt when
 * this one fails and more are allowed.
 *
 * The job is short: one request with a ten-second limit. Its own retries
 * are off, because each attempt is recorded and scheduled by the action.
 * It names the attempt it is to make, so a job that is queued twice makes
 * that attempt once.
 */
final class DeliverWebhook implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 30;

    /**
     * A delivery removed with its endpoint has nothing left to send.
     */
    public bool $deleteWhenMissingModels = true;

    /**
     * @param  int  $attempt  The attempt this job is to make, counted from one.
     */
    public function __construct(
        public WebhookDelivery $delivery,
        public int $attempt,
    ) {}

    public function handle(AttemptDeliveryAction $attempts): void
    {
        $this->again($attempts->handle($this->delivery, $this->attempt));
    }

    public function failed(?Throwable $exception): void
    {
        $this->again(app(AttemptDeliveryAction::class)->interrupted($this->delivery, $this->attempt));
    }

    private function again(?int $delay): void
    {
        if ($delay !== null) {
            self::dispatch($this->delivery, $this->attempt + 1)->delay($delay);
        }
    }
}
