<?php

declare(strict_types=1);

namespace App\Actions\Users;

use App\Actions\Mcp\RevokeMcpAccessAction;
use App\Actions\Users\Concerns\KeepsAnAdmin;
use App\Exceptions\InvariantViolationException;
use App\Models\User;
use App\Services\Demo\DemoMode;
use Illuminate\Support\Facades\DB;

/**
 * Takes away a user's access, or gives it back. The account and everything
 * recorded under it are kept, and their AI connections are revoked. The last
 * admin who can sign in is never deactivated, and neither is a demo account
 * while demo mode is on.
 */
final class DeactivateUserAction
{
    use KeepsAnAdmin;

    public function __construct(
        private readonly DemoMode $demo,
        private readonly RevokeMcpAccessAction $revokeAiConnections,
    ) {}

    /**
     * @throws InvariantViolationException
     */
    public function deactivate(User $user): User
    {
        return DB::transaction(function () use ($user): User {
            $user = User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();

            if (! $user->isActive()) {
                return $user;
            }

            $this->demo->assertMayChange($user);
            $this->assertAnotherAdminRemains($user, "{$user->name} is the only admin. Make someone else an admin first.");

            $user->forceFill(['deactivated_at' => now()])->save();
            $this->revokeAiConnections->everythingFor($user);

            return $user;
        });
    }

    public function reactivate(User $user): User
    {
        return DB::transaction(function () use ($user): User {
            $user = User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();

            $user->forceFill(['deactivated_at' => null])->save();

            return $user;
        });
    }
}
