<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\HouseholdFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Illuminate\Support\Carbon;

/**
 * The unit that receives mail and recognition. Every individual belongs to one.
 *
 * @property int $id
 * @property string $name
 * @property string $formal_salutation
 * @property string $informal_salutation
 * @property bool $has_custom_naming
 * @property array<string, mixed> $custom_fields
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Collection<int, Constituent> $members
 * @property-read Collection<int, Address> $addresses
 * @property-read Collection<int, Receipt> $receipts
 * @property-read Collection<int, Interaction> $interactions
 * @property-read Collection<int, Gift> $gifts
 * @property-read Collection<int, Tag> $tags
 * @property-read Collection<int, ExternalReference> $externalReferences
 */
#[Fillable(['name', 'formal_salutation', 'informal_salutation', 'has_custom_naming', 'custom_fields'])]
class Household extends Model
{
    /** @use HasFactory<HouseholdFactory> */
    use HasFactory;

    /** @var array<string, mixed> */
    protected $attributes = [
        'has_custom_naming' => false,
        'custom_fields' => '{}',
    ];

    /**
     * @return HasMany<Constituent, $this>
     */
    public function members(): HasMany
    {
        return $this->hasMany(Constituent::class);
    }

    /**
     * @return HasMany<Address, $this>
     */
    public function addresses(): HasMany
    {
        return $this->hasMany(Address::class);
    }

    /**
     * @return HasMany<Receipt, $this>
     */
    public function receipts(): HasMany
    {
        return $this->hasMany(Receipt::class);
    }

    /**
     * @return HasMany<Interaction, $this>
     */
    public function interactions(): HasMany
    {
        return $this->hasMany(Interaction::class);
    }

    /**
     * The gifts its current members made as legal donors.
     *
     * @return HasManyThrough<Gift, Constituent, $this>
     */
    public function gifts(): HasManyThrough
    {
        return $this->hasManyThrough(Gift::class, Constituent::class, 'household_id', 'donor_id');
    }

    /**
     * @return MorphToMany<Tag, $this>
     */
    public function tags(): MorphToMany
    {
        return $this->morphToMany(Tag::class, 'taggable');
    }

    /**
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
            'has_custom_naming' => 'boolean',
            'custom_fields' => 'array',
        ];
    }
}
