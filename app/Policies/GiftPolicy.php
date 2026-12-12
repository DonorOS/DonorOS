<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\Ability;
use App\Models\Gift;
use App\Models\User;

/**
 * The ledger. Whoever may work with gifts may see, record, and correct them.
 * A posted gift is still never edited: the actions see to that.
 */
final class GiftPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->allows(Ability::ManageGifts);
    }

    public function view(User $user, Gift $gift): bool
    {
        return $user->allows(Ability::ManageGifts);
    }

    public function create(User $user): bool
    {
        return $user->allows(Ability::ManageGifts);
    }

    public function update(User $user, Gift $gift): bool
    {
        return $user->allows(Ability::ManageGifts);
    }

    /**
     * Only a draft can be discarded, which `DiscardDraftGiftAction` checks.
     */
    public function delete(User $user, Gift $gift): bool
    {
        return $user->allows(Ability::ManageGifts);
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
