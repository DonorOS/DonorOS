<?php

declare(strict_types=1);

namespace App\Actions\Users;

use App\Models\User;

/**
 * Notes when a user last signed in, for Team & Access.
 */
final class RecordSignInAction
{
    public function handle(User $user): void
    {
        $user->forceFill(['last_login_at' => now()])->saveQuietly();
    }
}
