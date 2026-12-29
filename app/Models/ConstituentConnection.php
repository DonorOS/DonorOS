<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\ConnectionRole;
use App\Enums\ConnectionType;
use Database\Factories\ConstituentConnectionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Links two people on file: a parent and a child, siblings, friends, or
 * whoever introduced a donor. It is something to know them by. No giving,
 * credit, or mail follows from it.
 *
 * @property int $id
 * @property int $from_constituent_id
 * @property int $to_constituent_id
 * @property ConnectionType $type
 * @property string|null $description
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Constituent $from
 * @property-read Constituent $to
 */
#[Fillable([
    'from_constituent_id',
    'to_constituent_id',
    'type',
    'description',
])]
class ConstituentConnection extends Model
{
    /** @use HasFactory<ConstituentConnectionFactory> */
    use HasFactory;

    /**
     * The parent, or who made the introduction.
     *
     * @return BelongsTo<Constituent, $this>
     */
    public function from(): BelongsTo
    {
        return $this->belongsTo(Constituent::class, 'from_constituent_id');
    }

    /**
     * The child, or who was introduced.
     *
     * @return BelongsTo<Constituent, $this>
     */
    public function to(): BelongsTo
    {
        return $this->belongsTo(Constituent::class, 'to_constituent_id');
    }

    /**
     * The person at the other end from this one.
     */
    public function other(Constituent $person): Constituent
    {
        return $this->from_constituent_id === $person->id ? $this->to : $this->from;
    }

    /**
     * What the other person is to this one.
     */
    public function roleFor(Constituent $person): ConnectionRole
    {
        return ConnectionRole::of($this->type, otherIsFrom: $this->to_constituent_id === $person->id);
    }

    /**
     * The connections a person has, whichever end they are at.
     *
     * @param  Builder<static>  $query
     */
    #[Scope]
    protected function involving(Builder $query, int $constituentId): void
    {
        $query->where(fn (Builder $either) => $either
            ->where('from_constituent_id', $constituentId)
            ->orWhere('to_constituent_id', $constituentId));
    }

    /**
     * The connections between two people, whichever is at which end.
     *
     * @param  Builder<static>  $query
     */
    #[Scope]
    protected function between(Builder $query, int $oneId, int $otherId): void
    {
        $query->whereIn('from_constituent_id', [$oneId, $otherId])->whereIn('to_constituent_id', [$oneId, $otherId]);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => ConnectionType::class,
        ];
    }
}
