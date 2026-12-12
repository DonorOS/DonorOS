<?php

declare(strict_types=1);

namespace App\Actions\Users\Concerns;

use App\Exceptions\InvariantViolationException;
use App\Models\User;

/**
 * The rule that the workspace always has an admin who can sign in. Without
 * one, nobody could invite a user, change a role, or reach Settings.
 */
trait KeepsAnAdmin
{
    /**
     * Refuse a change that would take the last such admin away. The admins
     * are locked first, so two changes made at once cannot each count the
     * other's admin as the one who remains.
     *
     * @throws InvariantViolationException
     */
    private function assertAnotherAdminRemains(User $leaving, string $refusal): void
    {
        $admins = User::query()->activeAdmins()->orderBy('id')->lockForUpdate()->pluck('id');

        if ($admins->contains($leaving->id) && $admins->count() === 1) {
            throw new InvariantViolationException($refusal);
        }
    }
}
