<?php

declare(strict_types=1);

namespace App\Actions\Households;

use App\Enums\HouseholdRole;
use App\Exceptions\InvariantViolationException;
use App\Models\Constituent;
use App\Models\Household;
use App\Models\Interaction;
use App\Services\Constituents\MatchKeyService;
use App\Services\Households\HouseholdNamingService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Moves individuals between households and changes their roles.
 *
 * Membership is current, not historical: a person's gifts follow them to the
 * household they are in now. Every household with members has exactly one
 * primary member, and its names are regenerated after each change.
 */
final class ManageHouseholdMembersAction
{
    public function __construct(
        private readonly HouseholdNamingService $naming,
        private readonly MatchKeyService $matchKeys,
    ) {}

    /**
     * Move an individual into a household, leaving the one they were in.
     *
     * @throws InvariantViolationException
     */
    public function add(Household $household, Constituent $member, HouseholdRole $role = HouseholdRole::Other): Constituent
    {
        return DB::transaction(function () use ($household, $member, $role): Constituent {
            $member = $this->lockIndividual($member);
            $previous = $member->household;

            if ($role === HouseholdRole::Primary && $this->primaryOtherThan($household, $member) !== null) {
                throw new InvariantViolationException(
                    'The household already has a primary member. Add the person in another role, then make them the primary member.',
                );
            }

            $member->update(['household_id' => $household->id, 'household_role' => $role]);

            if ($previous !== null && $previous->isNot($household)) {
                $this->settle($previous, $member);
            }

            $this->settle($household, $member);

            // The household's addresses are the member's, so the match keys follow the move.
            $this->matchKeys->refresh($member);

            return $member->refresh();
        });
    }

    /**
     * Move an individual out of a shared household into a new one of their
     * own, and return the new household. Someone who is already on their own
     * stays where they are.
     *
     * @throws InvariantViolationException
     */
    public function remove(Constituent $member): Household
    {
        return DB::transaction(function () use ($member): Household {
            $member = $this->lockIndividual($member);
            $previous = $member->household()->firstOrFail();

            if ($previous->members()->count() === 1) {
                return $previous;
            }

            $member->household_role = HouseholdRole::Primary;

            $household = Household::create($this->naming->generate(new Collection([$member])));

            $member->update(['household_id' => $household->id]);

            $this->settle($previous, $member);

            $this->matchKeys->refresh($member);

            return $household;
        });
    }

    /**
     * Change a member's role. Making someone the primary member gives the
     * current primary member that person's old role.
     *
     * @throws InvariantViolationException
     */
    public function changeRole(Constituent $member, HouseholdRole $role): Constituent
    {
        return DB::transaction(function () use ($member, $role): Constituent {
            $member = $this->lockIndividual($member);
            $household = $member->household()->firstOrFail();

            if ($member->household_role === $role) {
                return $member;
            }

            if ($member->household_role === HouseholdRole::Primary) {
                throw new InvariantViolationException(
                    'A household needs a primary member. Make another member the primary member instead.',
                );
            }

            if ($role === HouseholdRole::Primary) {
                // Two statements, so the one-primary index never sees two at once.
                $this->primaryOtherThan($household, $member)?->update(['household_role' => $member->household_role]);
            }

            $member->update(['household_role' => $role]);

            $this->naming->refresh($household);

            return $member;
        });
    }

    private function lockIndividual(Constituent $member): Constituent
    {
        $member = Constituent::query()->whereKey($member->getKey())->lockForUpdate()->firstOrFail();

        if (! $member->isIndividual()) {
            throw new InvariantViolationException('Only an individual can belong to a household.');
        }

        return $member;
    }

    private function primaryOtherThan(Household $household, Constituent $member): ?Constituent
    {
        return $household->members()
            ->where('household_role', HouseholdRole::Primary)
            ->whereKeyNot($member->getKey())
            ->first();
    }

    /**
     * Put a household in order after its membership changed: dissolve it if
     * it is empty, and otherwise make sure it has a primary member and
     * current names.
     */
    private function settle(Household $household, Constituent $moved): void
    {
        $members = $household->members()->orderBy('id')->get();

        if ($members->isEmpty()) {
            $this->dissolve($household, $moved);

            return;
        }

        if (! $members->contains(fn (Constituent $member): bool => $member->household_role === HouseholdRole::Primary)) {
            $next = $members->first(fn (Constituent $member): bool => $member->household_role === HouseholdRole::Spouse)
                ?? $members->first();

            $next->update(['household_role' => HouseholdRole::Primary]);
        }

        $this->naming->refresh($household);
    }

    /**
     * Remove a household its last member has left. Its notes follow that
     * person. A household that receipts were issued to is kept, empty, so
     * that the receipts still have their recipient.
     */
    private function dissolve(Household $household, Constituent $lastMember): void
    {
        Interaction::query()
            ->where('household_id', $household->id)
            ->update(['household_id' => null, 'constituent_id' => $lastMember->id]);

        if ($household->receipts()->exists()) {
            return;
        }

        $household->tags()->detach();
        $household->externalReferences()->delete();
        $household->delete();
    }
}
