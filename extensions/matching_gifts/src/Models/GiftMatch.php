<?php

declare(strict_types=1);

namespace DonorOS\MatchingGifts\Models;

use App\Models\Constituent;
use App\Models\Gift;
use DonorOS\MatchingGifts\Database\Factories\GiftMatchFactory;
use DonorOS\MatchingGifts\Enums\MatchStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * An employer's match of one gift, from the day it is expected. Written
 * only through the actions in `DonorOS\MatchingGifts\Actions`.
 *
 * The gift, the employer, and the gift the employer made are read from the
 * core, and never written to.
 *
 * @property int $id
 * @property int $gift_id
 * @property int|null $employer_id
 * @property int $amount_cents
 * @property string $currency
 * @property MatchStatus $status
 * @property Carbon|null $submitted_on
 * @property Carbon|null $received_on
 * @property int|null $received_gift_id
 * @property string|null $closed_reason
 * @property int|null $created_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Gift $gift
 * @property-read Constituent|null $employer
 * @property-read Gift|null $receivedGift
 */
#[Table('ext_matching_gifts_matches')]
#[Fillable(['gift_id', 'employer_id', 'amount_cents', 'currency', 'status', 'submitted_on', 'received_on', 'received_gift_id', 'closed_reason', 'created_by'])]
#[UseFactory(GiftMatchFactory::class)]
final class GiftMatch extends Model
{
    /** @use HasFactory<GiftMatchFactory> */
    use HasFactory;

    /**
     * The donor's gift, which the employer matches.
     *
     * @return BelongsTo<Gift, $this>
     */
    public function gift(): BelongsTo
    {
        return $this->belongsTo(Gift::class);
    }

    /**
     * The employer, or null once its record is no longer on file.
     *
     * @return BelongsTo<Constituent, $this>
     */
    public function employer(): BelongsTo
    {
        return $this->belongsTo(Constituent::class, 'employer_id');
    }

    /**
     * The employer's own gift, once it has arrived.
     *
     * @return BelongsTo<Gift, $this>
     */
    public function receivedGift(): BelongsTo
    {
        return $this->belongsTo(Gift::class, 'received_gift_id');
    }

    /**
     * Matches that are still awaited.
     *
     * @param  Builder<$this>  $query
     */
    #[Scope]
    protected function open(Builder $query): void
    {
        $query->whereIn('status', MatchStatus::open());
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => MatchStatus::class,
            'submitted_on' => 'date',
            'received_on' => 'date',
        ];
    }
}
