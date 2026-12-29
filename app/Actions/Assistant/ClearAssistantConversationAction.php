<?php

declare(strict_types=1);

namespace App\Actions\Assistant;

use App\Models\AssistantConversation;
use App\Models\User;
use App\Services\Assistant\AssistantService;

/**
 * Lets a person's conversation go, so that the next question begins a new
 * one. What was saved from it stays, as does what it used.
 */
final class ClearAssistantConversationAction
{
    public function handle(User $user, string $sessionId): void
    {
        AssistantConversation::query()
            ->where('user_id', $user->id)
            ->where('session_key', AssistantService::sessionKey($sessionId))
            ->delete();
    }
}
