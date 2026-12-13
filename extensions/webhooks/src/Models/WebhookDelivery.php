<?php

declare(strict_types=1);

namespace DonorOS\Webhooks\Models;

use Carbon\Carbon;
use DonorOS\Webhooks\Database\Factories\WebhookDeliveryFactory;
use DonorOS\Webhooks\Enums\DeliveryStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One event sent to one endpoint, and what became of it. The payload holds
 * the event's ids and values, and never a name or a contact detail.
 *
 * @property int $id
 * @property string $uuid
 * @property int $endpoint_id
 * @property string $event
 * @property array<string, mixed> $payload
 * @property bool $is_test
 * @property DeliveryStatus $status
 * @property int $attempts
 * @property int|null $response_status
 * @property int|null $duration_ms
 * @property string|null $error
 * @property Carbon|null $last_attempt_at
 * @property Carbon|null $next_attempt_at
 * @property Carbon|null $delivered_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read WebhookEndpoint $endpoint
 */
#[Table('ext_webhooks_deliveries')]
#[Fillable(['uuid', 'endpoint_id', 'event', 'payload', 'is_test'])]
#[UseFactory(WebhookDeliveryFactory::class)]
final class WebhookDelivery extends Model
{
    /** @use HasFactory<WebhookDeliveryFactory> */
    use HasFactory;

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => 'pending',
        'attempts' => 0,
        'is_test' => false,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'is_test' => 'boolean',
            'status' => DeliveryStatus::class,
            'attempts' => 'integer',
            'response_status' => 'integer',
            'duration_ms' => 'integer',
            'last_attempt_at' => 'datetime',
            'next_attempt_at' => 'datetime',
            'delivered_at' => 'datetime',
        ];
    }

    /**
     * Whether a public demo recorded this delivery without sending it. A
     * request that was really delivered always has a response status.
     */
    public function isSimulated(): bool
    {
        return $this->status === DeliveryStatus::Delivered && $this->response_status === null;
    }

    /**
     * What became of the delivery, in a word.
     */
    public function outcomeLabel(): string
    {
        return $this->isSimulated() ? 'Simulated' : $this->status->getLabel();
    }

    public function outcomeColor(): string
    {
        return $this->isSimulated() ? 'info' : $this->status->getColor();
    }

    /**
     * @return BelongsTo<WebhookEndpoint, $this>
     */
    public function endpoint(): BelongsTo
    {
        return $this->belongsTo(WebhookEndpoint::class, 'endpoint_id');
    }
}
