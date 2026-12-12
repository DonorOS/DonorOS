<?php

declare(strict_types=1);

namespace App\Actions\Users;

use App\Enums\UserRole;
use App\Exceptions\InvariantViolationException;
use App\Mail\InvitationMail;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/**
 * Gives someone an account and invites them to choose a password.
 *
 * The account cannot be signed in to until its invitation is accepted: it
 * is created with a password nobody knows. The invitation is emailed, and
 * its link can also be copied from Team & Access, for an organization whose
 * mail is not set up yet.
 */
final class InviteUserAction
{
    public function __construct(
        private readonly CreateUserAction $create,
    ) {}

    /**
     * @throws InvariantViolationException
     */
    public function handle(string $name, string $email, UserRole $role): User
    {
        $user = DB::transaction(function () use ($name, $email, $role): User {
            $user = $this->create->handle($name, $email, $role, Str::random(64));
            $user->forceFill(['invited_at' => now()])->save();

            return $user;
        });

        Mail::to($user->email)->send(new InvitationMail($user));

        return $user;
    }

    /**
     * Send the invitation again, with a link that lasts as long as a new one.
     *
     * @throws InvariantViolationException
     */
    public function resend(User $user): User
    {
        $user = DB::transaction(function () use ($user): User {
            $user = User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();

            if ($user->invited_at === null || ! $user->isActive()) {
                throw new InvariantViolationException("{$user->name} has no invitation waiting.");
            }

            $user->forceFill(['invited_at' => now()])->save();

            return $user;
        });

        Mail::to($user->email)->send(new InvitationMail($user));

        return $user;
    }
}
