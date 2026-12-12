<?php

declare(strict_types=1);

namespace App\Services\Households;

use App\Enums\HouseholdRole;
use App\Models\Constituent;
use App\Models\Household;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Arr;

/**
 * Generates a household's list name and salutations from its members.
 */
final class HouseholdNamingService
{
    /**
     * Regenerate the stored names, unless they were written by hand.
     */
    public function refresh(Household $household): Household
    {
        if ($household->has_custom_naming) {
            return $household;
        }

        $members = $household->members()->orderBy('id')->get();

        if ($members->isNotEmpty()) {
            $household->update($this->generate($members));
        }

        return $household;
    }

    /**
     * @param  Collection<int, Constituent>  $members
     * @return array{name: string, formal_salutation: string, informal_salutation: string}
     */
    public function generate(Collection $members): array
    {
        $addressees = $this->addressees($members);

        $familyNames = $addressees
            ->map(fn (Constituent $member): ?string => $member->last_name ?? $member->first_name)
            ->filter()
            ->unique()
            ->values()
            ->all();

        $informalNames = $addressees
            ->map(fn (Constituent $member): ?string => $member->preferred_name ?? $member->first_name ?? $member->last_name)
            ->filter()
            ->values()
            ->all();

        return [
            'name' => Arr::join($familyNames, ' & ').' Household',
            'formal_salutation' => $this->formalSalutation($addressees),
            'informal_salutation' => Arr::join($informalNames, ', ', ' & '),
        ];
    }

    /**
     * The people a letter is addressed to: the living adults, primary member
     * first. A household with none falls back to its living members, then to
     * everyone, so the names are never empty.
     *
     * @param  Collection<int, Constituent>  $members
     * @return Collection<int, Constituent>
     */
    private function addressees(Collection $members): Collection
    {
        $living = $members->filter(
            fn (Constituent $member): bool => ! $member->is_deceased && ! $member->isArchived(),
        );

        $adults = $living->filter(
            fn (Constituent $member): bool => in_array($member->household_role, [HouseholdRole::Primary, HouseholdRole::Spouse], true),
        );

        $addressees = match (true) {
            $adults->isNotEmpty() => $adults,
            $living->isNotEmpty() => $living,
            default => $members,
        };

        return $addressees
            ->sortBy(fn (Constituent $member): int => $member->household_role === HouseholdRole::Primary ? 0 : 1, SORT_REGULAR)
            ->values();
    }

    /**
     * @param  Collection<int, Constituent>  $addressees
     */
    private function formalSalutation(Collection $addressees): string
    {
        $sharedLastName = $addressees->pluck('last_name')->unique()->count() === 1
            ? $addressees->first()?->last_name
            : null;

        $usesFirstNamesOnly = $addressees->count() > 1
            && $sharedLastName !== null
            && $addressees->every(fn (Constituent $member): bool => $member->first_name !== null
                && $member->prefix === null
                && $member->suffix === null);

        if ($usesFirstNamesOnly) {
            $firstNames = $addressees->map(fn (Constituent $member): string => (string) $member->first_name)->all();

            return Arr::join($firstNames, ', ', ' and ').' '.$sharedLastName;
        }

        $fullNames = $addressees
            ->map(fn (Constituent $member): string => implode(' ', array_filter(
                [$member->prefix, $member->first_name, $member->last_name, $member->suffix],
                filled(...),
            )))
            ->all();

        return Arr::join($fullNames, ', ', ' and ');
    }
}
