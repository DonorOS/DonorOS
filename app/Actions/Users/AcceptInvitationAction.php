<?php

declare(strict_types=1);

namespace App\Actions\Users;

use App\Exceptions\InvariantViolationException;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Sets the password an invited user chose, which ends the invitation. Its
 * link then leads nowhere.
 */
final class AcceptInvitationAction
{
    /**
     * @throws InvariantViolationException
     */
    public function handle(User $user, string $password): User
    {
        return DB::transaction(function () use ($user, $password): User {
            $user = User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();

            if ($user->invited_at === null || ! $user->isActive()) {
                throw new InvariantViolationException('This invitation is no longer open. Ask an admin for a new one.');
            }

            $user->forceFill([
                'password' => $password,
                'invited_at' => null,
                'email_verified_at' => now(),
            ])->save();

            return $user;
        });
    }
}
