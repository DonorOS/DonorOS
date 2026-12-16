<?php

declare(strict_types=1);

namespace App\Models;

use App\Casts\DateOnly;
use App\Models\Concerns\Archivable;
use Carbon\CarbonImmutable;
use Database\Factories\CampaignFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Carbon;

/**
 * Why a gift came in. An appeal is a campaign with a parent, and a campaign's
 * total includes its descendants.
 *
 * @property int $id
 * @property int|null $parent_id
 * @property string $name
 * @property string|null $code
 * @property CarbonImmutable|null $starts_on
 * @property CarbonImmutable|null $ends_on
 * @property int|null $goal_cents
 * @property string $currency
 * @property string|null $description
 * @property Carbon|null $archived_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Campaign|null $parent
 * @property-read Collection<int, Campaign> $children
 * @property-read Collection<int, GiftDesignation> $designations
 * @property-read Collection<int, ExternalReference> $externalReferences
 */
#[Fillable([
    'parent_id',
    'name',
    'code',
    'starts_on',
    'ends_on',
    'goal_cents',
    'currency',
    'description',
])]
class Campaign extends Model
{
    use Archivable;

    /** @use HasFactory<CampaignFactory> */
    use HasFactory;

    /** @var array<string, mixed> */
    protected $attributes = [
        'currency' => 'USD',
    ];

    /**
     * @return BelongsTo<Campaign, $this>
     */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    /**
     * @return HasMany<Campaign, $this>
     */
    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    /**
     * @return HasMany<GiftDesignation, $this>
     */
    public function designations(): HasMany
    {
        return $this->hasMany(GiftDesignation::class);
    }

    /**
     * The identifiers this record goes by in other systems, such as the one
     * it was imported from.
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
            'starts_on' => DateOnly::class,
            'ends_on' => DateOnly::class,
            'goal_cents' => 'integer',
            'archived_at' => 'datetime',
        ];
    }
}
