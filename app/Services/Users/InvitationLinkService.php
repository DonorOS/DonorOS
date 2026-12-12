<?php

declare(strict_types=1);

namespace App\Services\Users;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\URL;

/**
 * The link an invited user follows to choose their password.
 *
 * It is a signed address, so it cannot be guessed or altered. It stops
 * working a week after the invitation was sent, when the invitation is sent
 * again, and as soon as it is used.
 */
final class InvitationLinkService
{
    public const int DAYS_VALID = 7;

    public function for(User $user): string
    {
        return URL::temporarySignedRoute('invitation.show', $this->expiresAt($user), [
            'user' => $user->id,
            'sent' => $this->sent($user),
        ]);
    }

    /**
     * Whether a link is the one the user was last sent. Sending an
     * invitation again closes the links sent before it.
     */
    public function isCurrent(User $user, mixed $sent): bool
    {
        return $user->invited_at !== null && is_string($sent) && hash_equals($this->sent($user), $sent);
    }

    public function expiresAt(User $user): CarbonImmutable
    {
        return CarbonImmutable::instance($user->invited_at ?? now())->addDays(self::DAYS_VALID);
    }

    private function sent(User $user): string
    {
        return (string) ($user->invited_at ?? now())->getTimestamp();
    }
}
