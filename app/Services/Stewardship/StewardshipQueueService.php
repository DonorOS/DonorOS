<?php

declare(strict_types=1);

namespace App\Services\Stewardship;

use App\Enums\InteractionType;
use App\Enums\RecurringPlanStatus;
use App\Enums\StewardshipItemType;
use App\Models\Interaction;
use App\Models\RecurringPlan;
use App\Services\Stewardship\Data\StewardshipItem;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * The day's stewardship work in one list: recurring gifts that failed or are
 * past due, and tasks that are still open.
 */
final class StewardshipQueueService
{
    /**
     * The queue, most pressing first: overdue tasks, failed plans, past-due
     * plans, then the remaining tasks in the order they fall due.
     *
     * @return Collection<int, StewardshipItem>
     */
    public function items(?CarbonImmutable $today = null): Collection
    {
        $today ??= CarbonImmutable::today();

        return $this->plans()
            ->concat($this->tasks($today))
            ->sortBy(fn (StewardshipItem $item): array => [
                $this->rank($item),
                $item->dueOn?->format('Y-m-d') ?? '9999-12-31',
                $item->key,
            ])
            ->values();
    }

    public function count(): int
    {
        return $this->troubledPlans()->count() + $this->openTasks()->count();
    }

    /**
     * @return Collection<int, StewardshipItem>
     */
    private function plans(): Collection
    {
        return $this->troubledPlans()
            ->with('constituent')
            ->get()
            ->map(fn (RecurringPlan $plan): StewardshipItem => new StewardshipItem(
                type: StewardshipItemType::RecurringPlan,
                key: "plan-{$plan->id}",
                constituent: $plan->constituent,
                heading: $plan->status === RecurringPlanStatus::Failed
                    ? "{$plan->frequency->getLabel()} gift payment failed"
                    : "{$plan->frequency->getLabel()} gift is past due",
                detail: $this->failure($plan),
                dueOn: $plan->last_failed_at === null ? null : CarbonImmutable::parse($plan->last_failed_at)->startOfDay(),
                isOverdue: $plan->status === RecurringPlanStatus::Failed,
                plan: $plan,
            ))
            ->toBase();
    }

    /**
     * @return Collection<int, StewardshipItem>
     */
    private function tasks(CarbonImmutable $today): Collection
    {
        return $this->openTasks()
            ->with(['constituent', 'household.members', 'gift.donor'])
            ->get()
            ->map(fn (Interaction $task): StewardshipItem => new StewardshipItem(
                type: StewardshipItemType::Task,
                key: "task-{$task->id}",
                constituent: $task->constituent
                    ?? $task->gift->donor
                    ?? $task->household?->members->sortBy('id')->first(),
                heading: $task->subject ?? 'Follow up',
                detail: $task->body,
                dueOn: $task->due_on,
                isOverdue: $task->due_on !== null && $task->due_on->lessThan($today),
                task: $task,
            ))
            ->toBase();
    }

    /**
     * @return Builder<RecurringPlan>
     */
    private function troubledPlans(): Builder
    {
        return RecurringPlan::query()->whereIn('status', [RecurringPlanStatus::Failed, RecurringPlanStatus::PastDue]);
    }

    /**
     * @return Builder<Interaction>
     */
    private function openTasks(): Builder
    {
        return Interaction::query()->where('type', InteractionType::Task)->whereNull('completed_at');
    }

    private function rank(StewardshipItem $item): int
    {
        return match (true) {
            $item->type === StewardshipItemType::Task && $item->isOverdue => 0,
            $item->plan?->status === RecurringPlanStatus::Failed => 1,
            $item->plan?->status === RecurringPlanStatus::PastDue => 2,
            default => 3,
        };
    }

    private function failure(RecurringPlan $plan): ?string
    {
        $reason = $plan->last_failure_reason === null
            ? null
            : ucfirst(str_replace('_', ' ', $plan->last_failure_reason));

        $attempts = match (true) {
            $plan->failure_count === 1 => '1 failed attempt',
            $plan->failure_count > 1 => "{$plan->failure_count} failed attempts",
            default => null,
        };

        return implode(' · ', array_filter([$reason, $attempts])) ?: null;
    }
}
