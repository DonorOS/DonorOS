<?php

declare(strict_types=1);

namespace DonorOS\Webhooks\Services;

use App\Models\Constituent;
use DonorOS\Webhooks\Models\WebhookDelivery;
use DonorOS\Webhooks\Models\WebhookEndpoint;

/**
 * Writes the body of a request.
 *
 * The body names the delivery and the event, and carries the event's own
 * values under `data`. Where the endpoint asks for it, the constituent the
 * event is about is added by name and email address. Those are read here,
 * when the request is sent, so the delivery log never holds them.
 */
final class PayloadBuilder
{
    public function body(WebhookEndpoint $endpoint, WebhookDelivery $delivery): string
    {
        $body = [
            'id' => $delivery->uuid,
            'event' => $delivery->event,
            'created_at' => $delivery->created_at?->toIso8601ZuluString(),
            'test' => $delivery->is_test,
            'data' => $delivery->payload,
        ];

        if ($endpoint->includes_contact) {
            $constituent = $this->constituent($delivery->payload['constituent_id'] ?? null);

            if ($constituent !== null) {
                $body['constituent'] = $constituent;
            }
        }

        return json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    /**
     * @return array{id: int, type: string, name: string, email: string|null}|null
     */
    private function constituent(mixed $id): ?array
    {
        if (! is_int($id)) {
            return null;
        }

        $constituent = Constituent::query()->with('primaryEmail')->find($id);

        if ($constituent === null) {
            return null;
        }

        return [
            'id' => $constituent->id,
            'type' => $constituent->type->value,
            'name' => $constituent->display_name,
            'email' => $constituent->primaryEmail?->email,
        ];
    }
}
