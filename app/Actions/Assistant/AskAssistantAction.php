<?php

declare(strict_types=1);

namespace App\Actions\Assistant;

use App\Enums\AssistantDecision;
use App\Enums\AssistantMessageKind;
use App\Enums\AssistantStatus;
use App\Exceptions\InvariantViolationException;
use App\Models\AssistantConversation;
use App\Models\User;
use App\Services\Assistant\AssistantInstructions;
use App\Services\Assistant\AssistantService;
use App\Services\Assistant\Data\AssistantScreen;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Takes a person's question to the assistant. No provider is asked here:
 * `ContinueAssistantAction` does that, a step at a time.
 */
final class AskAssistantAction
{
    /**
     * The longest question, in characters.
     */
    public const int LONGEST = 4_000;

    public function __construct(
        private readonly AssistantService $assistant,
        private readonly AssistantInstructions $instructions,
    ) {}

    /**
     * @throws InvariantViolationException
     */
    public function handle(User $user, string $sessionId, string $question, AssistantScreen $screen): AssistantConversation
    {
        $question = trim($question);
        $refusal = $this->assistant->refusal($user);

        if ($refusal !== null) {
            throw new InvariantViolationException($refusal);
        }

        if ($question === '') {
            throw new InvariantViolationException('Write a question first.');
        }

        if (mb_strlen($question) > self::LONGEST) {
            throw new InvariantViolationException('Keep a question under '.number_format(self::LONGEST).' characters.');
        }

        $context = $this->instructions->context($user, $screen);

        return DB::transaction(function () use ($user, $sessionId, $question, $screen, $context): AssistantConversation {
            $key = AssistantService::sessionKey($sessionId);

            AssistantConversation::query()->createOrFirst(
                ['user_id' => $user->id, 'session_key' => $key],
                ['last_used_at' => CarbonImmutable::now()],
            );

            $conversation = AssistantConversation::query()
                ->where('user_id', $user->id)
                ->where('session_key', $key)
                ->lockForUpdate()
                ->sole();

            if ($conversation->status === AssistantStatus::Working && $conversation->isClaimed()) {
                throw new InvariantViolationException('The assistant is still answering. Wait for it, or stop it first.');
            }

            // A draft left undecided is not saved by asking something else.
            $conversation->messages()
                ->where('decision', AssistantDecision::Pending)
                ->update(['decision' => AssistantDecision::Declined]);

            $conversation->fill([
                'status' => AssistantStatus::Working,
                'turn' => $conversation->turn + 1,
                'steps' => 0,
                'areas' => [$screen->area->value],
                'screen' => $screen->toArray(),
                'problem' => null,
                'claim' => null,
                'claimed_until' => null,
                'last_used_at' => CarbonImmutable::now(),
            ])->save();

            $conversation->messages()->create([
                'turn' => $conversation->turn,
                'kind' => AssistantMessageKind::Question,
                'content' => ['text' => $question, 'context' => $context],
            ]);

            return $conversation;
        });
    }
}
