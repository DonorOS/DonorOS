<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\PhoneType;
use Database\Factories\PhoneNumberFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $constituent_id
 * @property string $number
 * @property string|null $extension
 * @property PhoneType $type
 * @property bool $is_primary
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Constituent $constituent
 */
#[Fillable(['constituent_id', 'number', 'extension', 'type', 'is_primary'])]
class PhoneNumber extends Model
{
    /** @use HasFactory<PhoneNumberFactory> */
    use HasFactory;

    /** @var array<string, mixed> */
    protected $attributes = [
        'type' => 'mobile',
        'is_primary' => false,
    ];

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
            'type' => PhoneType::class,
            'is_primary' => 'boolean',
        ];
    }
}
