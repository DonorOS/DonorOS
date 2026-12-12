<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\Ability;
use App\Models\GivingPage;
use App\Models\User;

/**
 * Giving pages are kept with campaigns and funds: whoever sees those sees
 * the pages, and whoever changes those changes the pages.
 */
final class GivingPagePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->allows(Ability::ViewCampaignsAndFunds);
    }

    public function view(User $user, GivingPage $page): bool
    {
        return $user->allows(Ability::ViewCampaignsAndFunds);
    }

    public function create(User $user): bool
    {
        return $user->allows(Ability::ManageCampaignsAndFunds);
    }

    public function update(User $user, GivingPage $page): bool
    {
        return $user->allows(Ability::ManageCampaignsAndFunds);
    }

    public function delete(User $user, GivingPage $page): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
