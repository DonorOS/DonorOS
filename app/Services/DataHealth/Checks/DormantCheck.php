<?php

declare(strict_types=1);

namespace App\Services\DataHealth\Checks;

use App\Enums\InteractionType;
use App\Enums\PledgeStatus;
use App\Enums\RecurringPlanStatus;
use App\Models\Constituent;
use App\Services\DataHealth\DataHealthCheck;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Constituents in use that nothing has happened with for three years: no
 * gift, soft credit, or contact, of their own or their household's, and no
 * pledge, recurring gift, or task still open. A candidate to archive, not
 * a fault.
 *
 * A household gives through one member, so a spouse who is never the donor
 * is not dormant while the household gives.
 */
final class DormantCheck implements DataHealthCheck
{
    public const string KEY = 'dormant';

    public const int MONTHS = 36;

    private const array LIVE_PLANS = [RecurringPlanStatus::Active, RecurringPlanStatus::PastDue, RecurringPlanStatus::Paused];

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return 'Dormant';
    }

    public function description(): string
    {
        return 'Constituents added more than three years ago with no gift and no contact since, and no pledge or recurring gift. Candidates to archive.';
    }

    public function count(): int
    {
        return $this->query()->count();
    }

    public function query(): Builder
    {
        $since = CarbonImmutable::today()->subMonths(self::MONTHS);
        $date = $since->toDateString();

        return Constituent::query()
            ->active()
            ->where('constituents.created_at', '<', $since)
            ->whereDoesntHave('gifts', fn (Builder $gift) => $gift->where('gift_date', '>=', $date))
            ->whereDoesntHave('softCredits', fn (Builder $credit) => $credit->whereHas('gift', fn (Builder $gift) => $gift->where('gift_date', '>=', $date)))
            ->whereDoesntHave('interactions', fn (Builder $interaction) => $interaction
                ->where('occurred_at', '>=', $since)
                ->orWhere(fn (Builder $task) => $task->where('type', InteractionType::Task)->whereNull('completed_at')))
            ->whereDoesntHave('recurringPlans', fn (Builder $plan) => $plan->whereIn('status', self::LIVE_PLANS))
            ->whereDoesntHave('pledges', fn (Builder $pledge) => $pledge->where('status', PledgeStatus::Active))
            ->whereDoesntHave('household.gifts', fn (Builder $gift) => $gift->where('gifts.gift_date', '>=', $date))
            ->whereDoesntHave('household.interactions', fn (Builder $interaction) => $interaction->where('occurred_at', '>=', $since));
    }

    public function detailLabel(): string
    {
        return 'On file';
    }

    public function detail(Constituent $constituent): ?string
    {
        return $constituent->created_at === null ? null : 'Added '.$constituent->created_at->format('M j, Y');
    }
}
