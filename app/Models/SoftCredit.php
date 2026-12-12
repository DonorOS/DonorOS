<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\SoftCreditType;
use Database\Factories\SoftCreditFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Recognition for someone associated with a gift they did not legally make.
 * It has no financial or tax effect and never enters revenue or a receipt.
 *
 * @property int $id
 * @property int $gift_id
 * @property int $constituent_id
 * @property SoftCreditType $type
 * @property int $amount_cents
 * @property int|null $created_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Gift $gift
 * @property-read Constituent $constituent
 */
#[Fillable(['gift_id', 'constituent_id', 'type', 'amount_cents', 'created_by'])]
class SoftCredit extends Model
{
    /** @use HasFactory<SoftCreditFactory> */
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
    public function constituent(): BelongsTo
    {
        return $this->belongsTo(Constituent::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => SoftCreditType::class,
            'amount_cents' => 'integer',
        ];
    }
}
