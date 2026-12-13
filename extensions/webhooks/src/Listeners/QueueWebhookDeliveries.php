<?php

declare(strict_types=1);

namespace DonorOS\Webhooks\Listeners;

use App\Contracts\Events\DomainEvent;
use DonorOS\Webhooks\Actions\QueueDeliveriesAction;
use Illuminate\Contracts\Queue\ShouldQueue;

/**
 * Hears every domain event and hands it to the endpoints that subscribed.
 * It runs on the queue, so the action that raised the event waits for
 * nothing.
 */
final class QueueWebhookDeliveries implements ShouldQueue
{
    public int $tries = 3;

    /**
     * @var list<int>
     */
    public array $backoff = [10, 60];

    public function __construct(
        private readonly QueueDeliveriesAction $queue,
    ) {}

    public function handle(DomainEvent $event): void
    {
        $this->queue->handle($event);
    }
}
