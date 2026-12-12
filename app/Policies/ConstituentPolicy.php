<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\Ability;
use App\Models\Constituent;
use App\Models\User;

/**
 * People and organizations. Finance reads them; development staff and admins
 * keep them.
 */
final class ConstituentPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->allows(Ability::ViewConstituents);
    }

    public function view(User $user, Constituent $constituent): bool
    {
        return $user->allows(Ability::ViewConstituents);
    }

    public function create(User $user): bool
    {
        return $user->allows(Ability::ManageConstituents);
    }

    public function update(User $user, Constituent $constituent): bool
    {
        return $user->allows(Ability::ManageConstituents);
    }

    /**
     * A constituent is archived or merged, never deleted.
     */
    public function delete(User $user, Constituent $constituent): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
