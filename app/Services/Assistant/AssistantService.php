<?php

declare(strict_types=1);

namespace App\Services\Assistant;

use App\Models\AssistantConversation;
use App\Models\User;
use App\Services\Auth\TwoStepSignIn;
use App\Services\Demo\DemoMode;
use App\Services\Organization\OrganizationSettingsService;
use InvalidArgumentException;

/**
 * Whether the assistant is there for a person, and which conversation is
 * theirs (RFC 004, sections 1 and 5).
 */
final class AssistantService
{
    public function __construct(
        private readonly AssistantDrivers $drivers,
        private readonly OrganizationSettingsService $settings,
        private readonly TwoStepSignIn $twoStep,
        private readonly DemoMode $demo,
    ) {}

    /**
     * Whether an admin has turned it on. On a demo it is always on, and
     * asks no provider.
     */
    public function isOn(): bool
    {
        return $this->demo->isEnabled() || $this->settings->current()->assistant_enabled;
    }

    /**
     * Whether the installation has what it needs to ask its provider. A
     * provider that is not registered is as good as none: every page of the
     * workspace asks this, and none may fail over it.
     */
    public function isConnected(): bool
    {
        try {
            return $this->drivers->current()->isConnected();
        } catch (InvalidArgumentException) {
            return false;
        }
    }

    public function isAvailableTo(User $user): bool
    {
        return $this->refusal($user) === null;
    }

    /**
     * Why a person cannot ask it anything, or null when they can.
     */
    public function refusal(User $user): ?string
    {
        return match (true) {
            ! $this->isOn() => 'An admin has turned the assistant off.',
            ! $user->isActive() || $this->twoStep->mustSetUp($user) => 'Set up two-step sign-in before you use the assistant.',
            ! $this->isConnected() => 'The assistant is not connected to an AI provider yet. An admin can connect one under AI Connections.',
            default => null,
        };
    }

    /**
     * The person's conversation in this sign-in, if they have begun one.
     */
    public function conversation(User $user, string $sessionId): ?AssistantConversation
    {
        return AssistantConversation::query()
            ->where('user_id', $user->id)
            ->where('session_key', self::sessionKey($sessionId))
            ->first();
    }

    /**
     * A conversation is found by a hash of the session's id. The id itself
     * would sign someone in as the person.
     */
    public static function sessionKey(string $sessionId): string
    {
        return hash('sha256', $sessionId);
    }
}
