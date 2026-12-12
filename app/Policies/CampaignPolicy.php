<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\Ability;
use App\Models\Campaign;
use App\Models\User;

/**
 * Campaigns. Everyone sees them; development staff and admins keep them.
 */
final class CampaignPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->allows(Ability::ViewCampaignsAndFunds);
    }

    public function view(User $user, Campaign $campaign): bool
    {
        return $user->allows(Ability::ViewCampaignsAndFunds);
    }

    public function create(User $user): bool
    {
        return $user->allows(Ability::ManageCampaignsAndFunds);
    }

    public function update(User $user, Campaign $campaign): bool
    {
        return $user->allows(Ability::ManageCampaignsAndFunds);
    }

    /**
     * A campaign is archived, never deleted.
     */
    public function delete(User $user, Campaign $campaign): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
