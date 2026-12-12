<?php

declare(strict_types=1);

namespace App\Actions\Users;

use App\Enums\UserRole;
use App\Exceptions\InvariantViolationException;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Creates an account that can be signed in to with the password given.
 *
 * Setup uses it for the first admin. Everyone after that is invited, and
 * chooses their own password.
 */
final class CreateUserAction
{
    /**
     * @throws InvariantViolationException
     */
    public function handle(string $name, string $email, UserRole $role, string $password): User
    {
        $name = trim((string) preg_replace('/\s+/', ' ', $name));
        $email = mb_strtolower(trim($email));

        if ($name === '') {
            throw new InvariantViolationException('Enter the person\'s name.');
        }

        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new InvariantViolationException('Enter a valid email address.');
        }

        if ($password === '') {
            throw new InvariantViolationException('Enter a password.');
        }

        return DB::transaction(function () use ($name, $email, $role, $password): User {
            if (User::query()->whereRaw('lower(email) = ?', [$email])->exists()) {
                throw new InvariantViolationException("{$email} already has an account.");
            }

            $user = new User(['name' => $name, 'email' => $email, 'password' => $password]);
            $user->forceFill(['role' => $role])->save();

            return $user;
        });
    }
}
