<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\TributeType;
use Database\Factories\GiftTributeFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A gift made in honor or in memory of someone. Kept apart from the gift so
 * that a name can be corrected after the gift is posted.
 *
 * @property int $id
 * @property int $gift_id
 * @property TributeType $type
 * @property string $honoree_name
 * @property int|null $honoree_constituent_id
 * @property string|null $notifyee_name
 * @property string|null $notifyee_email
 * @property string|null $notifyee_line1
 * @property string|null $notifyee_line2
 * @property string|null $notifyee_city
 * @property string|null $notifyee_region
 * @property string|null $notifyee_postal_code
 * @property string|null $notifyee_country
 * @property Carbon|null $notified_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Gift $gift
 * @property-read Constituent|null $honoree
 */
#[Fillable([
    'gift_id',
    'type',
    'honoree_name',
    'honoree_constituent_id',
    'notifyee_name',
    'notifyee_email',
    'notifyee_line1',
    'notifyee_line2',
    'notifyee_city',
    'notifyee_region',
    'notifyee_postal_code',
    'notifyee_country',
    'notified_at',
])]
class GiftTribute extends Model
{
    /** @use HasFactory<GiftTributeFactory> */
    use HasFactory;

    /**
     * @return BelongsTo<Gift, $this>
     */
    public function gift(): BelongsTo
    {
        return $this->belongsTo(Gift::class);
    }

    /**
     * @return BelongsTo<Constituent, $this>
     */
    public function honoree(): BelongsTo
    {
        return $this->belongsTo(Constituent::class, 'honoree_constituent_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => TributeType::class,
            'notified_at' => 'datetime',
        ];
    }
}
