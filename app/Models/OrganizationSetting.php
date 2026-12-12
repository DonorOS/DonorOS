<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\OrganizationSettingFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * The profile of the organization that owns this database. There is one row.
 *
 * @property int $id
 * @property string $name
 * @property int $fiscal_year_start_month
 * @property string $currency
 * @property int|null $annual_goal_cents
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['name', 'fiscal_year_start_month', 'currency', 'annual_goal_cents'])]
class OrganizationSetting extends Model
{
    /** @use HasFactory<OrganizationSettingFactory> */
    use HasFactory;

    /**
     * The key of the one row.
     */
    public const int SINGLETON_ID = 1;

    /** @var array<string, mixed> */
    protected $attributes = [
        'fiscal_year_start_month' => 1,
        'currency' => 'USD',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'fiscal_year_start_month' => 'integer',
            'annual_goal_cents' => 'integer',
        ];
    }
}
