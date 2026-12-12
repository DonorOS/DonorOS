<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\GiftDesignationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One part of a gift's split. The designations of a posted gift total its
 * amount. The amount is in the gift's currency.
 *
 * @property int $id
 * @property int $gift_id
 * @property int $fund_id
 * @property int|null $campaign_id
 * @property int $amount_cents
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Gift $gift
 * @property-read Fund $fund
 * @property-read Campaign|null $campaign
 */
#[Fillable(['gift_id', 'fund_id', 'campaign_id', 'amount_cents'])]
class GiftDesignation extends Model
{
    /** @use HasFactory<GiftDesignationFactory> */
    use HasFactory;

    /**
     * @return BelongsTo<Gift, $this>
     */
    public function gift(): BelongsTo
    {
        return $this->belongsTo(Gift::class);
    }

    /**
     * @return BelongsTo<Fund, $this>
     */
    public function fund(): BelongsTo
    {
        return $this->belongsTo(Fund::class);
    }

    /**
     * @return BelongsTo<Campaign, $this>
     */
    public function campaign(): BelongsTo
    {
        return $this->belongsTo(Campaign::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount_cents' => 'integer',
        ];
    }
}
