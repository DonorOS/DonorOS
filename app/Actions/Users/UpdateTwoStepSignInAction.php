<?php

declare(strict_types=1);

namespace App\Actions\Users;

use App\Exceptions\InvariantViolationException;
use App\Models\User;
use App\Services\Demo\DemoMode;
use Illuminate\Support\Facades\DB;
use SensitiveParameter;

/**
 * Saves what a person has set up for two-step sign-in: the secret their
 * authenticator app shares with DonorOS, their recovery codes, and whether
 * a code is emailed to them.
 *
 * A person changes their own from Sign-in security, once they have proved
 * who they are there. `reset()` is the way back for someone who has lost
 * their phone: an admin, or whoever runs the server, turns all of it off,
 * and the person signs in with their password and sets it up again.
 */
final class UpdateTwoStepSignInAction
{
    public function __construct(
        private readonly DemoMode $demo,
    ) {}

    /**
     * @param  string|null  $secret  Null turns the authenticator app off.
     *
     * @throws InvariantViolationException
     */
    public function saveAppSecret(User $user, #[SensitiveParameter] ?string $secret): User
    {
        return $this->save($user, ['app_authentication_secret' => $secret]);
    }

    /**
     * @param  list<string>|null  $hashes  The hash of each code. A code itself is shown once and never stored.
     *
     * @throws InvariantViolationException
     */
    public function saveRecoveryCodes(User $user, #[SensitiveParameter] ?array $hashes): User
    {
        return $this->save($user, ['app_authentication_recovery_codes' => $hashes]);
    }

    /**
     * @throws InvariantViolationException
     */
    public function emailCodes(User $user, bool $on): User
    {
        return $this->save($user, ['has_email_authentication' => $on]);
    }

    /**
     * Turn every second step off.
     *
     * @throws InvariantViolationException
     */
    public function reset(User $user): User
    {
        return $this->save($user, [
            'app_authentication_secret' => null,
            'app_authentication_recovery_codes' => null,
            'has_email_authentication' => false,
        ]);
    }

    /**
     * The row is locked and the person's own record is the one saved, so
     * that the sign-in page, which holds that record, reads what was
     * written.
     *
     * @param  array<string, mixed>  $values
     */
    private function save(User $user, #[SensitiveParameter] array $values): User
    {
        $this->demo->assertMayChange($user);

        return DB::transaction(function () use ($user, $values): User {
            User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();

            $user->forceFill($values)->save();

            return $user;
        });
    }
}
