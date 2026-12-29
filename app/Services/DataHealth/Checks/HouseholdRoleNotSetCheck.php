<?php

declare(strict_types=1);

namespace App\Services\DataHealth\Checks;

use App\Enums\ConnectionType;
use App\Enums\HouseholdRole;
use App\Models\Constituent;
use App\Models\Household;
use App\Services\DataHealth\DataHealthCheck;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * People an import placed in a household without a role in it, where no one
 * is the primary member's spouse. A household's name and salutation, and so
 * its joint statement, leave them out.
 *
 * A household put together by hand is left out, since whoever did so chose
 * each role, and so is one whose names were written by hand. Someone who is
 * connected to another member, as a sibling or a grown child, is no
 * spouse whose role was missed, and is left out too.
 */
final class HouseholdRoleNotSetCheck implements DataHealthCheck
{
    public const string KEY = 'household-role-not-set';

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return 'Household role not set';
    }

    public function description(): string
    {
        return 'People an import placed in a household without saying how they belong to it. A joint statement names the primary member and their spouse, so it leaves them out. On their profile, change the role of each who is a spouse or a child. Someone who is neither, such as a sibling, leaves this list once they are connected to another member under Connections.';
    }

    public function count(): int
    {
        return $this->query()->count();
    }

    public function query(): Builder
    {
        return Constituent::query()
            ->active()
            ->where('constituents.is_deceased', false)
            ->where('constituents.household_role', HouseholdRole::Other)
            ->whereHas('household', fn (Builder $household): Builder => $household
                ->where('has_custom_naming', false)
                // Only an import keeps the ID a household has in another system.
                ->whereHas('externalReferences')
                ->whereDoesntHave('members', fn (Builder $member): Builder => $member->where('household_role', HouseholdRole::Spouse)))
            ->whereNotExists($this->connectionWithinTheHousehold('from', 'to'))
            ->whereNotExists($this->connectionWithinTheHousehold('to', 'from'))
            ->with('household');
    }

    /**
     * A connection from the person, at one end of it, to someone in the
     * same household at the other. An introduction does not say how they
     * belong together.
     *
     * @param  'from'|'to'  $end
     * @param  'from'|'to'  $other
     * @return Closure(QueryBuilder): QueryBuilder
     */
    private function connectionWithinTheHousehold(string $end, string $other): Closure
    {
        return fn (QueryBuilder $connection): QueryBuilder => $connection
            ->from('constituent_connections')
            ->join('constituents as others', 'others.id', '=', "constituent_connections.{$other}_constituent_id")
            ->whereColumn("constituent_connections.{$end}_constituent_id", 'constituents.id')
            ->whereColumn('others.household_id', 'constituents.household_id')
            ->where('constituent_connections.type', '!=', ConnectionType::Introduction);
    }

    public function detailLabel(): string
    {
        return 'Household';
    }

    public function detail(Constituent $constituent): ?string
    {
        return $constituent->loadMissing('household')->household?->name;
    }
}
