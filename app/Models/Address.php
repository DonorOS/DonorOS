<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\AddressType;
use Database\Factories\AddressFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A postal address owned by a household or by a constituent, never both.
 *
 * @property int $id
 * @property int|null $household_id
 * @property int|null $constituent_id
 * @property AddressType $type
 * @property string $line1
 * @property string|null $line2
 * @property string|null $city
 * @property string|null $region
 * @property string|null $postal_code
 * @property string $country
 * @property bool $is_primary
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Household|null $household
 * @property-read Constituent|null $constituent
 */
#[Fillable([
    'household_id',
    'constituent_id',
    'type',
    'line1',
    'line2',
    'city',
    'region',
    'postal_code',
    'country',
    'is_primary',
])]
class Address extends Model
{
    /** @use HasFactory<AddressFactory> */
    use HasFactory;

    /** @var array<string, mixed> */
    protected $attributes = [
        'type' => 'home',
        'country' => 'US',
        'is_primary' => false,
    ];

    /**
     * @return BelongsTo<Household, $this>
     */
    public function household(): BelongsTo
    {
        return $this->belongsTo(Household::class);
    }

    /**
     * @return BelongsTo<Constituent, $this>
     */
    public function constituent(): BelongsTo
    {
        return $this->belongsTo(Constituent::class);
    }

    /**
     * The address as the lines of a mailing label. The country is left off
     * an address in the United States.
     *
     * @return list<string>
     */
    public function lines(): array
    {
        return array_values(array_filter([
            $this->line1,
            $this->line2,
            trim(implode(' ', array_filter([
                $this->city === null ? null : $this->city.',',
                $this->region,
                $this->postal_code,
            ], filled(...)))),
            $this->country === 'US' ? null : $this->country,
        ], filled(...)));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => AddressType::class,
            'is_primary' => 'boolean',
        ];
    }
}
