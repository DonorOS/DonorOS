<?php

declare(strict_types=1);

namespace App\Services\Assistant;

use App\Enums\AssistantDecision;
use App\Enums\AssistantMessageKind;
use App\Models\AssistantConversation;
use App\Models\AssistantMessage;
use App\Services\Assistant\Data\AssistantSaid;
use App\Services\Assistant\Data\PersonSaid;
use App\Services\Assistant\Data\ToolAnswered;
use App\Services\Assistant\Data\ToolCall;
use App\Services\Assistant\Data\ToolSpec;
use App\Services\Assistant\Drivers\AssistantDriver;
use Illuminate\Support\Collection;

/**
 * Turns a conversation into what a model is sent of it.
 *
 * The question being answered goes in full. Earlier ones go as far back as
 * `TURNS` and `LONGEST` allow, always whole, so that a tool's answer is
 * never sent without the call it answers.
 */
final class AssistantTranscript
{
    /**
     * How many questions are sent, the current one included.
     */
    private const int TURNS = 10;

    /**
     * The most characters of earlier questions that are sent.
     */
    private const int LONGEST = 160_000;

    /**
     * Said in the assistant's place where an earlier question was left
     * before it was answered, so that no call is left open.
     */
    private const string LEFT = 'I stopped there.';

    /**
     * Said in the person's place when the tools have changed part of the
     * way through their question.
     */
    private const string GO_ON = 'Go on with my last question. Your tools have changed since you began it.';

    /**
     * A mark of everything an answer is written under, besides the
     * conversation itself: the provider, the model, the instructions, and
     * the tools.
     *
     * @param  list<ToolSpec>  $tools
     */
    public function frame(AssistantDriver $driver, string $instructions, array $tools): string
    {
        return hash('sha256', serialize([
            $driver->provider(),
            $driver->model(),
            $instructions,
            array_map(fn (ToolSpec $tool): string => (string) json_encode([$tool->name, $tool->description, $tool->schema]), $tools),
        ]));
    }

    /**
     * What has been said so far, the oldest first.
     *
     * @return list<PersonSaid|AssistantSaid|ToolAnswered>
     */
    public function of(AssistantConversation $conversation, string $frame): array
    {
        $turns = $conversation->messages()
            ->where('turn', '>', $conversation->turn - self::TURNS)
            ->get()
            ->groupBy('turn');

        $transcript = $this->current($turns->pull($conversation->turn) ?? new Collection, $frame);
        $room = self::LONGEST;

        foreach ($turns->reverse() as $turn) {
            $earlier = $this->earlier($turn);
            $room -= $this->length($earlier);

            if ($room < 0) {
                break;
            }

            $transcript = [...$earlier, ...$transcript];
        }

        return $transcript;
    }

    /**
     * The question being answered. The provider's own answers to it go back
     * as they came, because a model may refuse to go on without them.
     *
     * It may as well refuse one that was written under another frame, as
     * all are once another area's tools are opened. What came before that
     * is then told in words, and the question is put again.
     *
     * @param  Collection<int, AssistantMessage>  $turn
     * @return list<PersonSaid|AssistantSaid|ToolAnswered>
     */
    private function current(Collection $turn, string $frame): array
    {
        $isReply = fn (AssistantMessage $message): bool => $message->kind === AssistantMessageKind::Reply;
        $turn = $turn->values();
        $stale = $turn->keys()->last(fn (int $at): bool => $isReply($turn[$at]) && ($turn[$at]->content['frame'] ?? null) !== $frame);

        if ($stale === null) {
            return $this->entries($turn, true);
        }

        $next = $turn->keys()->first(fn (int $at): bool => $at > $stale && $isReply($turn[$at])) ?? $turn->count();

        return [
            ...$this->earlier($turn->take($next)),
            new PersonSaid(self::GO_ON, (string) ($turn->first()->content['context'] ?? '')),
            ...$this->entries($turn->skip($next), true),
        ];
    }

    /**
     * @param  Collection<int, AssistantMessage>  $turn
     * @return list<PersonSaid|AssistantSaid|ToolAnswered>
     */
    private function earlier(Collection $turn): array
    {
        $entries = $this->entries($turn, false);
        $last = end($entries);

        return $last instanceof AssistantSaid && $last->calls === [] ? $entries : [...$entries, new AssistantSaid(self::LEFT)];
    }

    /**
     * @param  Collection<int, AssistantMessage>  $turn
     * @return list<PersonSaid|AssistantSaid|ToolAnswered>
     */
    private function entries(Collection $turn, bool $asTheyCame): array
    {
        $entries = [];

        foreach ($turn as $message) {
            $content = $message->content;

            $entries[] = match ($message->kind) {
                AssistantMessageKind::Question => new PersonSaid((string) $content['text'], (string) $content['context']),
                AssistantMessageKind::Reply => $this->reply($content, $asTheyCame),
                AssistantMessageKind::Lookup => new ToolAnswered(
                    (string) $content['call_id'],
                    (string) $content['tool'],
                    (string) $content['answer'],
                    (bool) $content['is_error'],
                ),
                AssistantMessageKind::Draft => new ToolAnswered(
                    (string) $content['call_id'],
                    (string) $content['tool'],
                    $this->decided($message),
                    $message->decision === AssistantDecision::Refused,
                ),
            };
        }

        return $entries;
    }

    /**
     * @param  array<string, mixed>  $content
     */
    private function reply(array $content, bool $asItCame): AssistantSaid
    {
        $calls = array_map(ToolCall::fromArray(...), array_values(array_filter((array) ($content['calls'] ?? []), is_array(...))));
        $text = (string) ($content['text'] ?? '');

        return new AssistantSaid(
            // A provider refuses an answer with nothing in it.
            $text === '' && $calls === [] ? self::LEFT : $text,
            $calls,
            $asItCame && is_string($content['payload'] ?? null) ? $content['payload'] : null,
        );
    }

    /**
     * What a model is told became of its draft.
     */
    private function decided(AssistantMessage $draft): string
    {
        return match ($draft->decision) {
            AssistantDecision::Saved, AssistantDecision::Refused => (string) ($draft->content['answer'] ?? ''),
            default => 'The person chose not to save this. Nothing was saved. Do not ask again unless they bring it up.',
        };
    }

    /**
     * @param  list<PersonSaid|AssistantSaid|ToolAnswered>  $entries
     */
    private function length(array $entries): int
    {
        return array_sum(array_map(fn (PersonSaid|AssistantSaid|ToolAnswered $entry): int => match (true) {
            $entry instanceof PersonSaid => strlen($entry->text) + strlen($entry->context),
            $entry instanceof AssistantSaid => strlen($entry->text) + strlen((string) json_encode(array_map(fn (ToolCall $call): array => $call->toArray(), $entry->calls))),
            default => strlen($entry->content),
        }, $entries));
    }
}
