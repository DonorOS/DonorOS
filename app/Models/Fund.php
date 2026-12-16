<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\FundRestriction;
use App\Models\Concerns\Archivable;
use Database\Factories\FundFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Carbon;

/**
 * Where the money goes. An accounting fact, frozen on a posted designation.
 *
 * @property int $id
 * @property string $name
 * @property string|null $code
 * @property string|null $gl_code
 * @property FundRestriction $restriction
 * @property string|null $description
 * @property bool $is_public
 * @property Carbon|null $archived_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Collection<int, GiftDesignation> $designations
 * @property-read Collection<int, ExternalReference> $externalReferences
 */
#[Fillable(['name', 'code', 'gl_code', 'restriction', 'description', 'is_public'])]
class Fund extends Model
{
    use Archivable;

    /** @use HasFactory<FundFactory> */
    use HasFactory;

    /** @var array<string, mixed> */
    protected $attributes = [
        'restriction' => 'unrestricted',
    ];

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
            'restriction' => FundRestriction::class,
            'is_public' => 'boolean',
            'archived_at' => 'datetime',
        ];
    }
}
