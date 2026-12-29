<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Models\User;
use App\Services\Demo\DemoMode;
use App\Services\Organization\OrganizationSettingsService;

/**
 * The rules of two-step sign-in: after a password, a code from the person's
 * authenticator app or from an email.
 *
 * Each person turns it on for themselves, and an admin may ask it of
 * everyone. A public demo offers none: its accounts are shared, and it
 * sends no email.
 */
final class TwoStepSignIn
{
    /**
     * Mailers that deliver nothing to a person. A code sent through one
     * would only be written to a log.
     */
    private const array MAILERS_THAT_SEND_NOTHING = ['log', 'array'];

    public function __construct(
        private readonly DemoMode $demo,
        private readonly OrganizationSettingsService $settings,
    ) {}

    public function isOffered(): bool
    {
        return ! $this->demo->isEnabled();
    }

    /**
     * Whether a code can reach a person by email. Until the installation
     * has a mail provider, only an authenticator app is offered.
     */
    public function canEmailCodes(): bool
    {
        return $this->isOffered()
            && ! in_array(config('mail.default'), self::MAILERS_THAT_SEND_NOTHING, true);
    }

    public function isOnFor(User $user): bool
    {
        return $this->usesApp($user) || $this->usesEmail($user);
    }

    public function usesApp(User $user): bool
    {
        return $this->isOffered() && filled($user->getAppAuthenticationSecret());
    }

    public function usesEmail(User $user): bool
    {
        return $this->canEmailCodes() && $user->hasEmailAuthentication();
    }

    /**
     * Whether the organization asks every person to use two-step sign-in.
     */
    public function isRequired(): bool
    {
        return $this->isOffered() && $this->settings->current()->requires_two_step_sign_in;
    }

    /**
     * Whether a person must set it up before they go on.
     */
    public function mustSetUp(User $user): bool
    {
        return $this->isRequired() && ! $this->isOnFor($user);
    }
}
