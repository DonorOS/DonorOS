<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\McpOutcome;
use App\Enums\McpPrimitiveKind;
use App\Enums\McpTier;
use App\Enums\McpTransport;
use Database\Factories\McpAuditLogFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Carbon;

/**
 * One request an AI connection made: a tool call, a prompt, or a resource
 * read, and how it ended. Written only by `RecordMcpInvocationAction`.
 *
 * Arguments that could hold a person's details are stored as a marker of
 * their type and length, never as they were given.
 *
 * @property int $id
 * @property int $user_id
 * @property string|null $client_id
 * @property string|null $token_id
 * @property string $connection_name
 * @property McpTransport $transport
 * @property McpPrimitiveKind $kind
 * @property string $name
 * @property McpTier $tier
 * @property McpOutcome $outcome
 * @property array<string, mixed> $arguments
 * @property string|null $message
 * @property string|null $subject_type
 * @property int|null $subject_id
 * @property int $duration_ms
 * @property Carbon $created_at
 * @property-read User $user
 * @property-read Model|null $subject
 */
#[Fillable([
    'user_id',
    'client_id',
    'token_id',
    'connection_name',
    'transport',
    'kind',
    'name',
    'tier',
    'outcome',
    'arguments',
    'message',
    'subject_type',
    'subject_id',
    'duration_ms',
])]
class McpAuditLog extends Model
{
    /** @use HasFactory<McpAuditLogFactory> */
    use HasFactory;

    /**
     * How long an entry is kept: a fiscal year and the audit after it.
     */
    public const int RETENTION_DAYS = 365;

    public const null UPDATED_AT = null;

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * The record the request wrote or read, when it was about one.
     *
     * @return MorphTo<Model, $this>
     */
    public function subject(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'transport' => McpTransport::class,
            'kind' => McpPrimitiveKind::class,
            'tier' => McpTier::class,
            'outcome' => McpOutcome::class,
            'arguments' => 'array',
            'subject_id' => 'integer',
            'duration_ms' => 'integer',
            'created_at' => 'datetime',
        ];
    }
}
