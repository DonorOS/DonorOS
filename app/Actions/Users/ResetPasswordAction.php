<?php

declare(strict_types=1);

namespace App\Actions\Users;

use App\Enums\UserStatus;
use App\Exceptions\InvariantViolationException;
use App\Models\User;
use App\Services\Demo\DemoMode;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use SensitiveParameter;

/**
 * Gives a user the password they chose from a reset link. Only someone who
 * could already sign in may choose one this way: a deactivated account stays
 * closed, and an invitation is still accepted through its own link. A demo
 * account keeps its password while demo mode is on.
 */
final class ResetPasswordAction
{
    public function __construct(
        private readonly DemoMode $demo,
    ) {}

    /**
     * @throws InvariantViolationException
     */
    public function handle(User $user, #[SensitiveParameter] string $password): User
    {
        return DB::transaction(function () use ($user, $password): User {
            $user = User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();

            if ($user->status() !== UserStatus::Active) {
                throw new InvariantViolationException('This account cannot choose a new password.');
            }

            $this->demo->assertMayChange($user);

            // A new remember token signs the account out everywhere else.
            $user->forceFill(['password' => $password, 'remember_token' => Str::random(60)])->save();

            return $user;
        });
    }
}
