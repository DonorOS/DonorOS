<?php

declare(strict_types=1);

namespace App\Actions\Assistant;

use App\Enums\AssistantDecision;
use App\Enums\AssistantMessageKind;
use App\Enums\AssistantStatus;
use App\Exceptions\InvariantViolationException;
use App\Models\AssistantConversation;
use App\Models\AssistantMessage;
use App\Models\User;
use App\Services\Assistant\AssistantToolbox;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Saves a draft the assistant set before a person, or lets it go, as they
 * decide (RFC 004, section 3). This is the only way the assistant's work
 * is ever written.
 *
 * What is saved is what they were shown: the arguments kept with the draft,
 * and none sent by the page. The tool that saves it checks the person's
 * role and every rule again.
 */
final class DecideAssistantDraftAction
{
    public function __construct(
        private readonly AssistantToolbox $toolbox,
        private readonly RunAssistantToolAction $tools,
    ) {}

    /**
     * @throws InvariantViolationException
     */
    public function handle(User $user, AssistantConversation $conversation, int $draftId, bool $save): AssistantMessage
    {
        return DB::transaction(function () use ($user, $conversation, $draftId, $save): AssistantMessage {
            $held = AssistantConversation::query()->lockForUpdate()->find($conversation->id);
            $draft = $held?->messages()->find($draftId);

            if ($held === null || $draft === null || $held->user_id !== $user->id) {
                throw new InvariantViolationException('That draft is no longer here. Ask again to prepare it.');
            }

            if ($draft->decision !== AssistantDecision::Pending || $held->status !== AssistantStatus::AwaitingApproval) {
                throw new InvariantViolationException('That draft has already been decided.');
            }

            $save ? $this->save($user, $held, $draft) : $draft->update(['decision' => AssistantDecision::Declined]);

            $this->goOn($held);

            return $draft;
        });
    }

    private function save(User $user, AssistantConversation $conversation, AssistantMessage $draft): void
    {
        $content = $draft->content;
        $tool = $this->toolbox->tools($user, $conversation->askedFrom(), $conversation->openAreas())[$content['tool']]
            ?? throw new InvariantViolationException('Your role no longer lets you save this.');

        $result = $this->tools->handle($user, $tool, (array) $content['arguments']);

        $draft->update([
            'decision' => $result->isError ? AssistantDecision::Refused : AssistantDecision::Saved,
            'content' => [...$content, 'answer' => $result->answer, 'review_url' => $result->reviewUrl],
        ]);
    }

    /**
     * Once every draft is decided, the assistant is told what became of
     * them. Where the person let all of them go, there is nothing for it to
     * add, and it is not asked.
     */
    private function goOn(AssistantConversation $conversation): void
    {
        $lastReply = (int) $conversation->messages()->reorder()->where('kind', AssistantMessageKind::Reply)->max('id');
        $decisions = $conversation->messages()->where('id', '>', $lastReply)->whereNotNull('decision')->pluck('decision');

        if ($decisions->contains(AssistantDecision::Pending)) {
            return;
        }

        $allDeclined = $decisions->every(fn (AssistantDecision $decision): bool => $decision === AssistantDecision::Declined);

        $conversation->fill([
            'status' => $allDeclined ? AssistantStatus::Ready : AssistantStatus::Working,
            'last_used_at' => CarbonImmutable::now(),
        ])->save();
    }
}
