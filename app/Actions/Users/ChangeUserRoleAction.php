<?php

declare(strict_types=1);

namespace App\Actions\Users;

use App\Actions\Users\Concerns\KeepsAnAdmin;
use App\Enums\UserRole;
use App\Exceptions\InvariantViolationException;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Changes what a user may do. The last admin who can sign in stays an admin.
 */
final class ChangeUserRoleAction
{
    use KeepsAnAdmin;

    /**
     * @throws InvariantViolationException
     */
    public function handle(User $user, UserRole $role): User
    {
        return DB::transaction(function () use ($user, $role): User {
            $user = User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();

            if ($role !== UserRole::Admin) {
                $this->assertAnotherAdminRemains($user, "{$user->name} is the only admin. Make someone else an admin first.");
            }

            $user->forceFill(['role' => $role])->save();

            return $user;
        });
    }
}
