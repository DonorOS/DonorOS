<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\Ability;
use App\Models\Fund;
use App\Models\User;

/**
 * Funds. Everyone sees them; development staff and admins keep them.
 */
final class FundPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->allows(Ability::ViewCampaignsAndFunds);
    }

    public function view(User $user, Fund $fund): bool
    {
        return $user->allows(Ability::ViewCampaignsAndFunds);
    }

    public function create(User $user): bool
    {
        return $user->allows(Ability::ManageCampaignsAndFunds);
    }

    public function update(User $user, Fund $fund): bool
    {
        return $user->allows(Ability::ManageCampaignsAndFunds);
    }

    /**
     * A fund is archived, never deleted.
     */
    public function delete(User $user, Fund $fund): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
