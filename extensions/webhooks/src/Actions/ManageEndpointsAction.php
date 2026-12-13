<?php

declare(strict_types=1);

namespace DonorOS\Webhooks\Actions;

use App\Enums\DomainEventType;
use App\Exceptions\InvariantViolationException;
use DonorOS\Webhooks\Actions\Data\EndpointData;
use DonorOS\Webhooks\Models\WebhookEndpoint;
use DonorOS\Webhooks\Services\Signer;
use DonorOS\Webhooks\Services\UrlGuard;
use Illuminate\Support\Facades\DB;

/**
 * Creates, changes, pauses, and removes endpoints, and gives each its
 * signing secret.
 *
 * The secret is made here and is readable from the endpoint this returns.
 * It is stored encrypted, and the workspace shows it once.
 */
final class ManageEndpointsAction
{
    public function __construct(
        private readonly UrlGuard $guard,
        private readonly Signer $signer,
    ) {}

    /**
     * @throws InvariantViolationException
     */
    public function create(EndpointData $data): WebhookEndpoint
    {
        $attributes = $this->attributes($data);

        return DB::transaction(function () use ($attributes): WebhookEndpoint {
            $endpoint = new WebhookEndpoint($attributes);
            $endpoint->forceFill(['secret' => $this->signer->newSecret()])->save();

            return $endpoint;
        });
    }

    /**
     * @throws InvariantViolationException
     */
    public function update(WebhookEndpoint $endpoint, EndpointData $data): WebhookEndpoint
    {
        $attributes = $this->attributes($data);

        return DB::transaction(function () use ($endpoint, $attributes): WebhookEndpoint {
            $endpoint = $this->lock($endpoint);
            $endpoint->fill($attributes)->save();

            return $endpoint;
        });
    }

    /**
     * Replace the signing secret. Requests signed from now on verify only
     * against the new one.
     */
    public function rotateSecret(WebhookEndpoint $endpoint): WebhookEndpoint
    {
        return DB::transaction(function () use ($endpoint): WebhookEndpoint {
            $endpoint = $this->lock($endpoint);
            $endpoint->forceFill(['secret' => $this->signer->newSecret()])->save();

            return $endpoint;
        });
    }

    /**
     * Stop sending to an endpoint. Deliveries that were waiting are not
     * sent.
     */
    public function pause(WebhookEndpoint $endpoint): WebhookEndpoint
    {
        return $this->setActive($endpoint, false);
    }

    /**
     * @throws InvariantViolationException When the address is no longer one a request may go to.
     */
    public function resume(WebhookEndpoint $endpoint): WebhookEndpoint
    {
        $this->guard->check($endpoint->url);

        return $this->setActive($endpoint, true);
    }

    /**
     * Remove an endpoint and its delivery log.
     */
    public function delete(WebhookEndpoint $endpoint): void
    {
        DB::transaction(fn () => $this->lock($endpoint)->delete());
    }

    private function setActive(WebhookEndpoint $endpoint, bool $isActive): WebhookEndpoint
    {
        return DB::transaction(function () use ($endpoint, $isActive): WebhookEndpoint {
            $endpoint = $this->lock($endpoint);
            $endpoint->fill(['is_active' => $isActive])->save();

            return $endpoint;
        });
    }

    private function lock(WebhookEndpoint $endpoint): WebhookEndpoint
    {
        return WebhookEndpoint::query()->whereKey($endpoint->getKey())->lockForUpdate()->firstOrFail();
    }

    /**
     * Check what was entered and give it as the endpoint's attributes.
     *
     * @return array{name: string, url: string, events: list<string>, includes_contact: bool}
     *
     * @throws InvariantViolationException
     */
    private function attributes(EndpointData $data): array
    {
        $name = trim($data->name);
        $url = trim($data->url);

        if ($name === '') {
            throw new InvariantViolationException('Give the endpoint a name.');
        }

        if (mb_strlen($name) > 100) {
            throw new InvariantViolationException('The name can be at most 100 characters.');
        }

        if (strlen($url) > 2048) {
            throw new InvariantViolationException('The address can be at most 2,048 characters.');
        }

        if ($data->events === []) {
            throw new InvariantViolationException('Choose at least one event to send.');
        }

        $this->guard->check($url);

        return [
            'name' => $name,
            'url' => $url,
            'events' => array_values(array_unique(array_map(
                fn (DomainEventType $event): string => $event->value,
                $data->events,
            ))),
            'includes_contact' => $data->includesContact,
        ];
    }
}
