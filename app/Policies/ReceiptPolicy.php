<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\Ability;
use App\Models\Receipt;
use App\Models\User;

/**
 * Receipts and statements, which name a donor and what they gave.
 */
final class ReceiptPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->allows(Ability::ManageGifts);
    }

    public function view(User $user, Receipt $receipt): bool
    {
        return $user->allows(Ability::ManageGifts);
    }

    public function create(User $user): bool
    {
        return $user->allows(Ability::ManageGifts);
    }

    /**
     * Voiding, reissuing, and sending again.
     */
    public function update(User $user, Receipt $receipt): bool
    {
        return $user->allows(Ability::ManageGifts);
    }

    /**
     * A receipt is voided, never deleted.
     */
    public function delete(User $user, Receipt $receipt): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
