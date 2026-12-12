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
 * @property Carbon|null $archived_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Collection<int, GiftDesignation> $designations
 */
#[Fillable(['name', 'code', 'gl_code', 'restriction', 'description'])]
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
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'restriction' => FundRestriction::class,
            'archived_at' => 'datetime',
        ];
    }
}
