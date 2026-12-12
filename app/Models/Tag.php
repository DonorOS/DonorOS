<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\TagFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $name
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Collection<int, Constituent> $constituents
 * @property-read Collection<int, Household> $households
 * @property-read Collection<int, Gift> $gifts
 */
#[Fillable(['name'])]
class Tag extends Model
{
    /** @use HasFactory<TagFactory> */
    use HasFactory;

    /**
     * @return MorphToMany<Constituent, $this>
     */
    public function constituents(): MorphToMany
    {
        return $this->morphedByMany(Constituent::class, 'taggable');
    }

    /**
     * @return MorphToMany<Household, $this>
     */
    public function households(): MorphToMany
    {
        return $this->morphedByMany(Household::class, 'taggable');
    }

    /**
     * @return MorphToMany<Gift, $this>
     */
    public function gifts(): MorphToMany
    {
        return $this->morphedByMany(Gift::class, 'taggable');
    }
}
