<?php

declare(strict_types=1);

namespace App\Services\DataHealth\Checks;

use App\Enums\InteractionType;
use App\Enums\PledgeStatus;
use App\Enums\RecurringPlanStatus;
use App\Models\Constituent;
use App\Services\DataHealth\DataHealthCheck;
use Illuminate\Database\Eloquent\Builder;

/**
 * Constituents marked deceased who still have a recurring gift that can
 * charge, a pledge being paid, or a task to do. Archived records are kept
 * in: archiving a record does not end its recurring gift.
 */
final class DeceasedWithOpenItemsCheck implements DataHealthCheck
{
    public const string KEY = 'deceased-with-open-items';

    private const array LIVE_PLANS = [RecurringPlanStatus::Active, RecurringPlanStatus::PastDue, RecurringPlanStatus::Paused];

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return 'Deceased with open items';
    }

    public function description(): string
    {
        return 'Constituents marked deceased who still have a recurring gift, a pledge being paid, or an open task.';
    }

    public function count(): int
    {
        return $this->query()->count();
    }

    public function query(): Builder
    {
        $plans = fn (Builder $plan): Builder => $plan->whereIn('status', self::LIVE_PLANS);
        $pledges = fn (Builder $pledge): Builder => $pledge->where('status', PledgeStatus::Active);
        $tasks = fn (Builder $task): Builder => $task->where('type', InteractionType::Task)->whereNull('completed_at');

        return Constituent::query()
            ->where('constituents.is_deceased', true)
            ->where(fn (Builder $query) => $query
                ->whereHas('recurringPlans', $plans)
                ->orWhereHas('pledges', $pledges)
                ->orWhereHas('interactions', $tasks))
            ->withCount(['recurringPlans as live_plans_count' => $plans, 'pledges as active_pledges_count' => $pledges, 'interactions as open_tasks_count' => $tasks]);
    }

    public function detailLabel(): string
    {
        return 'Still open';
    }

    public function detail(Constituent $constituent): ?string
    {
        $items = array_filter([
            $this->counted((int) $constituent->getAttribute('live_plans_count'), 'recurring gift'),
            $this->counted((int) $constituent->getAttribute('active_pledges_count'), 'pledge'),
            $this->counted((int) $constituent->getAttribute('open_tasks_count'), 'open task'),
        ]);

        return $items === [] ? null : ucfirst(implode(', ', $items));
    }

    private function counted(int $count, string $noun): ?string
    {
        return match (true) {
            $count === 0 => null,
            $count === 1 => "1 {$noun}",
            default => "{$count} {$noun}s",
        };
    }
}
