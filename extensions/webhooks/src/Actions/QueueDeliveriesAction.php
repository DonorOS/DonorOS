<?php

declare(strict_types=1);

namespace DonorOS\Webhooks\Actions;

use App\Contracts\Events\DomainEvent;
use DonorOS\Webhooks\Jobs\DeliverWebhook;
use DonorOS\Webhooks\Models\WebhookDelivery;
use DonorOS\Webhooks\Models\WebhookEndpoint;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Records a delivery for each endpoint that should hear of an event, and
 * queues a job to send it.
 *
 * The deliveries of one event are saved together or not at all, so an
 * event that is worked again after a failure is not sent twice.
 */
final class QueueDeliveriesAction
{
    /**
     * The name a test event is sent under.
     */
    public const string TEST_EVENT = 'webhook.test';

    public function __construct(
        private readonly Repository $config,
    ) {}

    /**
     * @return Collection<int, WebhookDelivery>
     */
    public function handle(DomainEvent $event): Collection
    {
        $name = $event->type()->value;

        $deliveries = DB::transaction(fn (): Collection => WebhookEndpoint::query()
            ->active()
            ->orderBy('id')
            ->get()
            ->filter(fn (WebhookEndpoint $endpoint): bool => $endpoint->subscribesTo($name))
            ->map(fn (WebhookEndpoint $endpoint): WebhookDelivery => $this->record($endpoint, $name, $event->payload()))
            ->values());

        // Housekeeping never fails the event that prompted it.
        rescue(fn () => $this->prune());

        return $deliveries;
    }

    /**
     * Send an endpoint a test event, whether or not it is paused.
     */
    public function test(WebhookEndpoint $endpoint): WebhookDelivery
    {
        return DB::transaction(fn (): WebhookDelivery => $this->record(
            $endpoint,
            self::TEST_EVENT,
            ['message' => 'A test event from DonorOS.'],
            isTest: true,
        ));
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function record(WebhookEndpoint $endpoint, string $event, array $payload, bool $isTest = false): WebhookDelivery
    {
        $delivery = WebhookDelivery::create([
            'uuid' => (string) Str::uuid(),
            'endpoint_id' => $endpoint->id,
            'event' => $event,
            'payload' => $payload,
            'is_test' => $isTest,
        ]);

        DeliverWebhook::dispatch($delivery, 1)->afterCommit();

        return $delivery;
    }

    /**
     * Drop deliveries older than the log keeps, at most once a day.
     */
    private function prune(): void
    {
        if (! Cache::add('ext_webhooks:pruned', true, now()->addDay())) {
            return;
        }

        $days = max(1, (int) $this->config->get('donoros-webhooks.retention_days', 30));

        WebhookDelivery::query()->where('created_at', '<', now()->subDays($days))->delete();
    }
}
