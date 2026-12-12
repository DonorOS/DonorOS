<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\WebhookEventStatus;
use Database\Factories\PaymentWebhookEventFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One event a payment gateway delivered. The gateway's identifier for the
 * event is unique to its row, which is what makes a second delivery do
 * nothing. The body is not kept, only its hash.
 *
 * Rows are written by `App\Actions\Payments`, never filled from a request.
 *
 * @property int $id
 * @property string $provider
 * @property string $external_event_id
 * @property string $type
 * @property bool $livemode
 * @property WebhookEventStatus $status
 * @property string $payload_hash
 * @property string|null $summary
 * @property string|null $error
 * @property int $attempts
 * @property Carbon $received_at
 * @property Carbon|null $processed_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class PaymentWebhookEvent extends Model
{
    /** @use HasFactory<PaymentWebhookEventFactory> */
    use HasFactory;

    /** @var array<string, mixed> */
    protected $attributes = [
        'livemode' => false,
        'status' => 'received',
        'attempts' => 0,
    ];

    /**
     * Whether the event can be worked again: it failed, or it was received
     * and never finished.
     */
    public function canBeRetried(): bool
    {
        return ! $this->status->isSettled();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'livemode' => 'boolean',
            'status' => WebhookEventStatus::class,
            'attempts' => 'integer',
            'received_at' => 'datetime',
            'processed_at' => 'datetime',
        ];
    }
}
