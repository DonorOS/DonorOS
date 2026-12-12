<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\CustomFieldEntity;
use App\Enums\CustomFieldType;
use App\Models\Concerns\Archivable;
use Database\Factories\CustomFieldDefinitionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Describes a field an organization defined for itself. The value lives in
 * the record's `custom_fields` column under the definition's key.
 *
 * @property int $id
 * @property CustomFieldEntity $entity
 * @property string $key
 * @property string $label
 * @property CustomFieldType $type
 * @property list<string>|null $options
 * @property bool $is_required
 * @property int $sort_order
 * @property Carbon|null $archived_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['entity', 'key', 'label', 'type', 'options', 'is_required', 'sort_order'])]
class CustomFieldDefinition extends Model
{
    use Archivable;

    /** @use HasFactory<CustomFieldDefinitionFactory> */
    use HasFactory;

    /** @var array<string, mixed> */
    protected $attributes = [
        'is_required' => false,
        'sort_order' => 0,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'entity' => CustomFieldEntity::class,
            'type' => CustomFieldType::class,
            'options' => 'array',
            'is_required' => 'boolean',
            'sort_order' => 'integer',
            'archived_at' => 'datetime',
        ];
    }
}
