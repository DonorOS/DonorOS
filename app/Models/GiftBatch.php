<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\GiftBatchStatus;
use Database\Factories\GiftBatchFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Gifts keyed together and checked against a tally before they are posted.
 * The status is not mass assignable: the batch actions write it.
 *
 * @property int $id
 * @property string|null $name
 * @property string $currency
 * @property int|null $expected_count
 * @property int|null $expected_total_cents
 * @property GiftBatchStatus $status
 * @property Carbon|null $closed_at
 * @property int|null $closed_by
 * @property Carbon|null $posted_at
 * @property int|null $posted_by
 * @property int|null $created_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Collection<int, Gift> $gifts
 */
#[Fillable(['name', 'currency', 'expected_count', 'expected_total_cents', 'created_by'])]
class GiftBatch extends Model
{
    /** @use HasFactory<GiftBatchFactory> */
    use HasFactory;

    /** @var array<string, mixed> */
    protected $attributes = [
        'currency' => 'USD',
        'status' => 'open',
    ];

    /**
     * @return HasMany<Gift, $this>
     */
    public function gifts(): HasMany
    {
        return $this->hasMany(Gift::class, 'batch_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'expected_count' => 'integer',
            'expected_total_cents' => 'integer',
            'status' => GiftBatchStatus::class,
            'closed_at' => 'datetime',
            'posted_at' => 'datetime',
        ];
    }
}
