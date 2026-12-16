<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\MatchKeyKind;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What a constituent's name and contact details come to when they are
 * compared. Written by `MatchKeyService` and by nothing else.
 *
 * @property int $id
 * @property int $constituent_id
 * @property MatchKeyKind $kind
 * @property string $key
 * @property-read Constituent $constituent
 */
#[Fillable(['constituent_id', 'kind', 'key'])]
class ConstituentMatchKey extends Model
{
    public $timestamps = false;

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
            'kind' => MatchKeyKind::class,
        ];
    }
}
