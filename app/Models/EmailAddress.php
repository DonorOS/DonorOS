<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\EmailType;
use Database\Factories\EmailAddressFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $constituent_id
 * @property string $email
 * @property EmailType $type
 * @property bool $is_primary
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Constituent $constituent
 */
#[Fillable(['constituent_id', 'email', 'type', 'is_primary'])]
class EmailAddress extends Model
{
    /** @use HasFactory<EmailAddressFactory> */
    use HasFactory;

    /** @var array<string, mixed> */
    protected $attributes = [
        'type' => 'personal',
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
     * Addresses are stored in lower case so that matching is exact.
     *
     * @return Attribute<string, string>
     */
    protected function email(): Attribute
    {
        return Attribute::make(
            set: fn (string $value): string => mb_strtolower(trim($value)),
        );
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => EmailType::class,
            'is_primary' => 'boolean',
        ];
    }
}
