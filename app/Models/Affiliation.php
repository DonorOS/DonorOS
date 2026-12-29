<?php

declare(strict_types=1);

namespace App\Models;

use App\Casts\DateOnly;
use App\Enums\AffiliationRole;
use Carbon\CarbonImmutable;
use Database\Factories\AffiliationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Links an individual to an organization: a board seat, a job, or an advisory
 * role over a donor-advised fund. It is current until it has an end date, and
 * stays as history once it has.
 *
 * @property int $id
 * @property int $constituent_id
 * @property int $organization_id
 * @property AffiliationRole $role
 * @property string|null $title
 * @property bool $is_primary_contact
 * @property CarbonImmutable|null $started_on
 * @property CarbonImmutable|null $ended_on
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Constituent $constituent
 * @property-read Constituent $organization
 */
#[Fillable([
    'constituent_id',
    'organization_id',
    'role',
    'title',
    'is_primary_contact',
    'started_on',
    'ended_on',
])]
class Affiliation extends Model
{
    /** @use HasFactory<AffiliationFactory> */
    use HasFactory;

    /** @var array<string, mixed> */
    protected $attributes = [
        'is_primary_contact' => false,
    ];

    /**
     * The individual.
     *
     * @return BelongsTo<Constituent, $this>
     */
    public function constituent(): BelongsTo
    {
        return $this->belongsTo(Constituent::class);
    }

    /**
     * The organization.
     *
     * @return BelongsTo<Constituent, $this>
     */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Constituent::class, 'organization_id');
    }

    /**
     * The title and the role, or the role alone when the title says no more.
     */
    public function inWords(): string
    {
        $role = $this->role->getLabel();

        return $this->title === null || mb_strtolower($this->title) === mb_strtolower($role) ? $role : "{$this->title} · {$role}";
    }

    public function isCurrent(): bool
    {
        return $this->ended_on === null;
    }

    /**
     * @param  Builder<static>  $query
     */
    #[Scope]
    protected function current(Builder $query): void
    {
        $query->whereNull('ended_on');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'role' => AffiliationRole::class,
            'is_primary_contact' => 'boolean',
            'started_on' => DateOnly::class,
            'ended_on' => DateOnly::class,
        ];
    }
}
