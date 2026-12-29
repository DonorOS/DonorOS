<?php

declare(strict_types=1);

namespace DonorOS\VolunteerHours\Models;

use App\Casts\DateOnly;
use App\Models\Constituent;
use Carbon\CarbonImmutable;
use DonorOS\VolunteerHours\Database\Factories\ShiftFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One stretch of time a person gave. Written only through the actions in
 * `DonorOS\VolunteerHours\Actions`.
 *
 * It may point to a core model and read it. It never writes to one.
 *
 * @property int $id
 * @property int $constituent_id
 * @property CarbonImmutable $worked_on
 * @property int $minutes
 * @property string $activity
 * @property int|null $created_by
 * @property-read Constituent|null $volunteer
 */
#[Table('ext_volunteer_hours_shifts')]
#[Fillable(['constituent_id', 'worked_on', 'minutes', 'activity', 'created_by'])]
#[UseFactory(ShiftFactory::class)]
final class Shift extends Model
{
    /** @use HasFactory<ShiftFactory> */
    use HasFactory;

    /**
     * Who worked it, or null once their record is no longer on file.
     *
     * @return BelongsTo<Constituent, $this>
     */
    public function volunteer(): BelongsTo
    {
        return $this->belongsTo(Constituent::class, 'constituent_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            // A day with no time. Laravel's own `date` cast stores a time as
            // well, and a period's last day would then be missed on SQLite.
            'worked_on' => DateOnly::class,
        ];
    }
}
