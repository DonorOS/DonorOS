<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\AssistantArea;
use Database\Factories\AssistantUsageFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * What one request to an AI provider used, and an estimate of what it
 * cost. It holds nothing of what was asked or answered, and outlasts the
 * conversation it was for.
 *
 * @property int $id
 * @property int $user_id
 * @property string $provider
 * @property string $model
 * @property AssistantArea $area
 * @property int $input_tokens
 * @property int $output_tokens
 * @property int $cache_read_tokens
 * @property int $cache_write_tokens
 * @property int|null $cost_micros Millionths of a US dollar, or null where no price is known.
 * @property Carbon $created_at
 * @property-read User $user
 */
#[Table('assistant_usage')]
#[Fillable(['user_id', 'provider', 'model', 'area', 'input_tokens', 'output_tokens', 'cache_read_tokens', 'cache_write_tokens', 'cost_micros'])]
class AssistantUsage extends Model
{
    /** @use HasFactory<AssistantUsageFactory> */
    use HasFactory;

    /**
     * How long it is kept: a year, and the month it is compared with.
     */
    public const int RETENTION_DAYS = 400;

    public const null UPDATED_AT = null;

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'area' => AssistantArea::class,
            'input_tokens' => 'integer',
            'output_tokens' => 'integer',
            'cache_read_tokens' => 'integer',
            'cache_write_tokens' => 'integer',
            'cost_micros' => 'integer',
            'created_at' => 'datetime',
        ];
    }
}
