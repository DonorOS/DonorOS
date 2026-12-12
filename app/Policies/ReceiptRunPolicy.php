<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\Ability;
use App\Models\ReceiptRun;
use App\Models\User;

/**
 * Bulk runs of receipts and their printable packets.
 */
final class ReceiptRunPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->allows(Ability::ManageGifts);
    }

    public function view(User $user, ReceiptRun $receiptRun): bool
    {
        return $user->allows(Ability::ManageGifts);
    }

    public function create(User $user): bool
    {
        return $user->allows(Ability::ManageGifts);
    }
}
