<?php

declare(strict_types=1);

namespace App\Services\DataHealth\Checks;

use App\Enums\HouseholdRole;
use App\Models\Constituent;
use App\Models\Household;
use App\Services\DataHealth\DataHealthCheck;
use Illuminate\Database\Eloquent\Builder;

/**
 * People an import placed in a household without a role in it, where no one
 * is the primary member's spouse. A household's name and salutation, and so
 * its joint statement, leave them out.
 *
 * A household put together by hand is left out, since whoever did so chose
 * each role, and so is one whose names were written by hand.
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
        return 'People an import placed in a household without saying how they belong to it. A joint statement names the primary member and their spouse, so it leaves them out. On their profile, change the role of each who is a spouse or a child.';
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
            ->with('household');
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
