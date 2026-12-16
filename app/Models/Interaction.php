<?php

declare(strict_types=1);

namespace App\Models;

use App\Casts\DateOnly;
use App\Enums\InteractionType;
use Carbon\CarbonImmutable;
use Database\Factories\InteractionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Carbon;

/**
 * A call, email, meeting, note, or task about one constituent, household, or gift.
 *
 * @property int $id
 * @property InteractionType $type
 * @property int|null $constituent_id
 * @property int|null $household_id
 * @property int|null $gift_id
 * @property string|null $subject
 * @property string|null $body
 * @property Carbon|null $occurred_at
 * @property CarbonImmutable|null $due_on
 * @property int|null $assigned_to
 * @property Carbon|null $completed_at
 * @property int|null $created_by
 * @property string|null $created_via The AI connection that logged it, when one did (RFC 003).
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Constituent|null $constituent
 * @property-read Household|null $household
 * @property-read Gift|null $gift
 * @property-read User|null $assignee
 * @property-read User|null $author
 * @property-read Collection<int, ExternalReference> $externalReferences
 */
#[Fillable([
    'type',
    'constituent_id',
    'household_id',
    'gift_id',
    'subject',
    'body',
    'occurred_at',
    'due_on',
    'assigned_to',
    'completed_at',
    'created_by',
    'created_via',
])]
class Interaction extends Model
{
    /** @use HasFactory<InteractionFactory> */
    use HasFactory;

    /**
     * @return BelongsTo<Constituent, $this>
     */
    public function constituent(): BelongsTo
    {
        return $this->belongsTo(Constituent::class);
    }

    /**
     * @return BelongsTo<Household, $this>
     */
    public function household(): BelongsTo
    {
        return $this->belongsTo(Household::class);
    }

    /**
     * @return BelongsTo<Gift, $this>
     */
    public function gift(): BelongsTo
    {
        return $this->belongsTo(Gift::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * What the interaction was known by in a system it was imported from.
     *
     * @return MorphMany<ExternalReference, $this>
     */
    public function externalReferences(): MorphMany
    {
        return $this->morphMany(ExternalReference::class, 'referenceable');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => InteractionType::class,
            'occurred_at' => 'datetime',
            'due_on' => DateOnly::class,
            'completed_at' => 'datetime',
        ];
    }
}
