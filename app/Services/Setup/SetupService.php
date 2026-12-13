<?php

declare(strict_types=1);

namespace App\Services\Setup;

use App\Models\User;
use App\Services\Demo\DemoMode;

/**
 * Whether this installation still has to be set up.
 */
final class SetupService
{
    public function __construct(
        private readonly DemoMode $demo,
    ) {}

    /**
     * Setup is needed until someone has an account. After that it is closed
     * for good, whatever became of the account.
     *
     * A demo is never set up by a visitor: its accounts come from the
     * seeder, and are missing only for a moment while its data is reset.
     */
    public function isNeeded(): bool
    {
        return ! $this->demo->isEnabled() && User::query()->doesntExist();
    }
}
