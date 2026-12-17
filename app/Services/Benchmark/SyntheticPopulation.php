<?php

declare(strict_types=1);

namespace App\Services\Benchmark;

use App\Enums\HouseholdRole;
use App\Enums\RecurringPlanStatus;
use App\Services\Benchmark\Data\SeedPlan;
use Generator;
use InvalidArgumentException;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * Who the synthetic nonprofit's constituents are, without any detail: each
 * household or organization, who in it gives, and how. It follows a random
 * sequence of its own, so it is the same each time it is read, and it
 * decides how many gifts each donor gives before anything is written.
 *
 * @phpstan-type Shape array{role: HouseholdRole|null, giver: bool, weight: int, plan: array{months: int, ago: int, status: RecurringPlanStatus}|null}
 * @phpstan-type Unit array{kind: string, members: list<Shape>}
 */
final readonly class SyntheticPopulation
{
    /**
     * The most a single donor's share of the gifts may outweigh the least.
     */
    private const int MOST_WEIGHT = 400;

    public function __construct(
        private SeedPlan $plan,
    ) {}

    /**
     * How many gifts each donor gives who gives once at a time, so that
     * with the monthly gifts they come to the plan's number exactly. Each
     * gives one, and the rest are shared by weight.
     *
     * @return list<int>
     *
     * @throws InvalidArgumentException When the plan asks for fewer gifts than its donors give at the least.
     */
    public function giftCounts(): array
    {
        $weights = [];
        $installments = 0;

        foreach ($this->units() as $unit) {
            foreach ($unit['members'] as $member) {
                if ($member['plan'] !== null) {
                    $installments += $member['plan']['months'];
                } elseif ($member['giver']) {
                    $weights[] = $member['weight'];
                }
            }
        }

        $least = $installments + count($weights);
        $extra = $this->plan->gifts - $least;

        if ($extra < 0) {
            throw new InvalidArgumentException(sprintf(
                'The donors among %s constituents give at least %s gifts. Ask for at least that many gifts, or for fewer constituents.',
                number_format($this->plan->constituents),
                number_format($least),
            ));
        }

        $total = array_sum($weights);
        $shares = array_map(fn (int $weight): int => $total === 0 ? 0 : intdiv($weight * $extra, $total), $weights);
        // What rounding down left over goes one each to the first donors.
        $left = $extra - array_sum($shares);
        $counts = [];

        foreach ($shares as $i => $share) {
            $counts[] = 1 + $share + ($i < $left ? 1 : 0);
        }

        return $counts;
    }

    /**
     * Each household or organization, in order.
     *
     * @return Generator<int, Unit>
     */
    public function units(): Generator
    {
        $random = new Randomizer(new Mt19937($this->plan->seed));
        $left = $this->plan->constituents;
        $months = $this->plan->years * 12;

        while ($left > 0) {
            $roll = $this->chance($random);
            $kind = match (true) {
                $roll < 0.05 => 'organization',
                $roll < 0.056 => 'duplicate',
                default => 'household',
            };
            $size = min($left, $kind === 'household' ? $this->householdSize($random) : 1);
            $members = [];

            for ($i = 0; $i < $size; $i++) {
                $role = match (true) {
                    $kind === 'organization' => null,
                    $i === 0 => HouseholdRole::Primary,
                    $i === 1 => $this->chance($random) < 0.8 ? HouseholdRole::Spouse : HouseholdRole::Other,
                    default => HouseholdRole::Child,
                };
                $odds = match (true) {
                    $kind === 'organization' => 0.85,
                    $kind === 'duplicate' => 0.3,
                    $role === HouseholdRole::Primary => 0.88,
                    $role === HouseholdRole::Spouse => 0.3,
                    default => 0.03,
                };
                $giver = $this->chance($random) < $odds;
                $plan = null;
                $weight = 0;

                if ($giver && $kind === 'household' && $i < 2 && $this->chance($random) < 0.05) {
                    $plan = $this->planShape($random, $months);
                } elseif ($giver) {
                    // A Pareto tail: most give a little, a few a great deal.
                    $weight = (int) round(min(self::MOST_WEIGHT, (1.0 - $this->chance($random)) ** (-1 / 1.2)) * 1_000);
                }

                $members[] = ['role' => $role, 'giver' => $giver, 'weight' => $weight, 'plan' => $plan];
            }

            $left -= $size;

            yield ['kind' => $kind, 'members' => $members];
        }
    }

    /**
     * A monthly gift: how many months ago it began, how it stands, and how
     * many of its payments went through.
     *
     * @return array{months: int, ago: int, status: RecurringPlanStatus}
     */
    private function planShape(Randomizer $random, int $months): array
    {
        $ago = $random->getInt(1, $months);
        $roll = $this->chance($random);
        $status = match (true) {
            $roll < 0.78 => RecurringPlanStatus::Active,
            $roll < 0.82 => RecurringPlanStatus::PastDue,
            $roll < 0.85 => RecurringPlanStatus::Failed,
            $roll < 0.87 => RecurringPlanStatus::Paused,
            default => RecurringPlanStatus::Canceled,
        };

        return [
            'months' => match ($status) {
                RecurringPlanStatus::Active => $ago,
                RecurringPlanStatus::PastDue => max(1, $ago - 1),
                RecurringPlanStatus::Failed => max(1, $ago - 2),
                RecurringPlanStatus::Paused => max(1, $ago - $random->getInt(1, 3)),
                RecurringPlanStatus::Canceled => $random->getInt(1, $ago),
            },
            'ago' => $ago,
            'status' => $status,
        ];
    }

    private function householdSize(Randomizer $random): int
    {
        $roll = $this->chance($random);

        return match (true) {
            $roll < 0.5 => 1,
            $roll < 0.85 => 2,
            $roll < 0.95 => 3,
            default => 4,
        };
    }

    /**
     * @phpstan-impure
     */
    private function chance(Randomizer $random): float
    {
        return $random->getFloat(0.0, 1.0);
    }
}
