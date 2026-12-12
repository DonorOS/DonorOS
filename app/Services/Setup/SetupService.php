<?php

declare(strict_types=1);

namespace App\Services\Setup;

use App\Models\User;

/**
 * Whether this installation still has to be set up.
 */
final class SetupService
{
    /**
     * Setup is needed until someone has an account. After that it is closed
     * for good, whatever became of the account.
     */
    public function isNeeded(): bool
    {
        return User::query()->doesntExist();
    }
}
