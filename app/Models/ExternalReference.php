<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\ExternalReferenceFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Carbon;

/**
 * A record's identifier in another system, such as a previous donor database
 * or a payment gateway. Imports and syncs match on it, so they can be rerun.
 *
 * @property int $id
 * @property string $referenceable_type
 * @property int $referenceable_id
 * @property string $source
 * @property string $external_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Model $referenceable
 */
#[Fillable(['referenceable_type', 'referenceable_id', 'source', 'external_id'])]
class ExternalReference extends Model
{
    /** @use HasFactory<ExternalReferenceFactory> */
    use HasFactory;

    /**
     * @return MorphTo<Model, $this>
     */
    public function referenceable(): MorphTo
    {
        return $this->morphTo();
    }
}
