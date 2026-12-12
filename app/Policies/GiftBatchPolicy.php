<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\Ability;
use App\Models\GiftBatch;
use App\Models\User;

/**
 * Batches of gifts keyed together.
 */
final class GiftBatchPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->allows(Ability::ManageGifts);
    }

    public function view(User $user, GiftBatch $giftBatch): bool
    {
        return $user->allows(Ability::ManageGifts);
    }

    public function create(User $user): bool
    {
        return $user->allows(Ability::ManageGifts);
    }

    public function update(User $user, GiftBatch $giftBatch): bool
    {
        return $user->allows(Ability::ManageGifts);
    }

    /**
     * Only a batch that was never posted can be discarded, which `ManageGiftBatchAction` checks.
     */
    public function delete(User $user, GiftBatch $giftBatch): bool
    {
        return $user->allows(Ability::ManageGifts);
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
