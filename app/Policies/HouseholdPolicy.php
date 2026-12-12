<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\Ability;
use App\Models\Household;
use App\Models\User;

/**
 * Households follow the people in them.
 */
final class HouseholdPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->allows(Ability::ViewConstituents);
    }

    public function view(User $user, Household $household): bool
    {
        return $user->allows(Ability::ViewConstituents);
    }

    public function create(User $user): bool
    {
        return $user->allows(Ability::ManageConstituents);
    }

    public function update(User $user, Household $household): bool
    {
        return $user->allows(Ability::ManageConstituents);
    }

    public function delete(User $user, Household $household): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
