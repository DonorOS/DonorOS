<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\Ability;
use App\Models\User;

/**
 * The team. Only an admin sees who has an account or changes what they may
 * do. The rule that one admin always remains is kept by the actions in
 * `App\Actions\Users`.
 */
final class UserPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->allows(Ability::ManageTeam);
    }

    public function view(User $user, User $member): bool
    {
        return $user->allows(Ability::ManageTeam);
    }

    public function create(User $user): bool
    {
        return $user->allows(Ability::ManageTeam);
    }

    public function update(User $user, User $member): bool
    {
        return $user->allows(Ability::ManageTeam);
    }

    /**
     * An account is deactivated, never deleted: its user's name stays on
     * what they recorded.
     */
    public function delete(User $user, User $member): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
