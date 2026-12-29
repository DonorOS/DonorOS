<?php

declare(strict_types=1);

namespace App\Actions\Assistant;

use App\Enums\AssistantStatus;
use App\Models\AssistantConversation;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Stops the assistant where it is. A request already waiting on the
 * provider runs its course, and what it answers is let go.
 */
final class StopAssistantAction
{
    public function handle(User $user, AssistantConversation $conversation): void
    {
        DB::transaction(function () use ($user, $conversation): void {
            $held = AssistantConversation::query()->lockForUpdate()->find($conversation->id);

            if ($held === null || $held->user_id !== $user->id || ! in_array($held->status, [AssistantStatus::Working, AssistantStatus::Stalled], true)) {
                return;
            }

            $held->fill(['status' => AssistantStatus::Ready, 'problem' => null, 'claim' => null, 'claimed_until' => null])->save();
        });
    }
}
