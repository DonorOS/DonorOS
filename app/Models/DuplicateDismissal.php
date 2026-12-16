<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Two constituents a person compared and found to be different. Written
 * only by `DismissDuplicateAction`.
 *
 * @property int $id
 * @property int $constituent_id The lower id of the two.
 * @property int $other_constituent_id
 * @property int|null $dismissed_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Constituent $constituent
 * @property-read Constituent $otherConstituent
 * @property-read User|null $dismissedBy
 */
#[Fillable(['constituent_id', 'other_constituent_id', 'dismissed_by'])]
class DuplicateDismissal extends Model
{
    /**
     * @return BelongsTo<Constituent, $this>
     */
    public function constituent(): BelongsTo
    {
        return $this->belongsTo(Constituent::class);
    }

    /**
     * @return BelongsTo<Constituent, $this>
     */
    public function otherConstituent(): BelongsTo
    {
        return $this->belongsTo(Constituent::class, 'other_constituent_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function dismissedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'dismissed_by');
    }
}
