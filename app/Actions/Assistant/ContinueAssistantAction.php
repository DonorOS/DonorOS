<?php

declare(strict_types=1);

namespace App\Actions\Assistant;

use App\Actions\Assistant\Data\ToolResult;
use App\Enums\AssistantArea;
use App\Enums\AssistantDecision;
use App\Enums\AssistantMessageKind;
use App\Enums\AssistantStatus;
use App\Enums\McpTier;
use App\Exceptions\AssistantUnavailableException;
use App\Mcp\Contracts\ProposesDraft;
use App\Mcp\Tools\DonorOsTool;
use App\Models\AssistantConversation;
use App\Models\User;
use App\Services\Assistant\AssistantDrivers;
use App\Services\Assistant\AssistantInstructions;
use App\Services\Assistant\AssistantService;
use App\Services\Assistant\AssistantToolbox;
use App\Services\Assistant\AssistantTranscript;
use App\Services\Assistant\AssistantUsageService;
use App\Services\Assistant\Data\ModelRequest;
use App\Services\Assistant\Data\ToolCall;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Takes the assistant one step further with a question (RFC 004, section
 * 5): asks the provider once, saves what it answered, and runs the tools it
 * asked for. The page calls it again until there is nothing left to do.
 *
 * The provider is asked outside a transaction, under a claim that lapses,
 * so that a page that was closed holds nothing up. What it answered, and
 * what the tools answered it, are saved together or not at all.
 */
final class ContinueAssistantAction
{
    /**
     * The most a provider is asked for one question. On the last, the model
     * is told to answer with what it has.
     */
    public const int MOST_STEPS = 10;

    /**
     * How many requests may wait on a provider at once, for the whole
     * installation. Each holds one of the web server's few workers.
     */
    public const int AT_ONCE = 3;

    /**
     * Longer than a driver waits for its provider, and the tools after it.
     */
    private const int CLAIM_SECONDS = 90;

    public function __construct(
        private readonly AssistantService $assistant,
        private readonly AssistantDrivers $drivers,
        private readonly AssistantInstructions $instructions,
        private readonly AssistantToolbox $toolbox,
        private readonly AssistantTranscript $transcript,
        private readonly AssistantUsageService $usage,
        private readonly RunAssistantToolAction $tools,
        private readonly RecordAssistantUsageAction $record,
    ) {}

    /**
     * @param  bool  $again  Whether the person asked to try a step that failed once more.
     */
    public function handle(User $user, AssistantConversation $conversation, bool $again = false): void
    {
        $claim = $this->claim($user, $conversation, $again);

        if ($claim === null) {
            return;
        }

        $refusal = $this->assistant->refusal($user) ?? $this->usage->refusal();

        if ($refusal !== null) {
            $this->stall($conversation, $claim, $refusal);

            return;
        }

        try {
            $this->step($user, $conversation->refresh(), $claim);
        } catch (AssistantUnavailableException $exception) {
            $this->stall($conversation, $claim, $exception->getMessage());
        } catch (Throwable $exception) {
            report($exception);

            $this->stall($conversation, $claim, 'Something went wrong while the assistant was answering.');
        }
    }

    /**
     * Take the conversation for this request, unless another has it, there
     * is nothing to do, or too many are waiting already. In the last case
     * the page asks again shortly.
     */
    private function claim(User $user, AssistantConversation $conversation, bool $again): ?string
    {
        return DB::transaction(function () use ($user, $conversation, $again): ?string {
            $held = $this->held($conversation);
            $waiting = [AssistantStatus::Working, ...$again ? [AssistantStatus::Stalled] : []];

            if ($held === null || $held->user_id !== $user->id || ! in_array($held->status, $waiting, true) || $held->isClaimed()) {
                return null;
            }

            if (AssistantConversation::query()->where('claimed_until', '>', CarbonImmutable::now())->count() >= self::AT_ONCE) {
                return null;
            }

            $claim = Str::random(40);

            $held->fill([
                'status' => AssistantStatus::Working,
                'steps' => $held->steps + 1,
                'problem' => null,
                'claim' => $claim,
                'claimed_until' => CarbonImmutable::now()->addSeconds(self::CLAIM_SECONDS),
                'last_used_at' => CarbonImmutable::now(),
            ])->save();

            return $claim;
        });
    }

    /**
     * @throws AssistantUnavailableException
     */
    private function step(User $user, AssistantConversation $conversation, string $claim): void
    {
        $driver = $this->drivers->current();
        $screen = $conversation->askedFrom();
        $instructions = $this->instructions->text();
        $specs = $this->toolbox->specs($user, $screen, $conversation->openAreas());
        $frame = $this->transcript->frame($driver, $instructions, $specs);
        $mayUseTools = $conversation->steps < self::MOST_STEPS;

        $reply = $driver->respond(new ModelRequest(
            instructions: $instructions,
            tools: $specs,
            transcript: $this->transcript->of($conversation, $frame),
            screen: $screen,
            mayUseTools: $mayUseTools,
        ));

        // What it used is kept whatever becomes of its answer.
        $this->record->handle($user, $driver, $screen->area, $reply->usage);

        // Some servers let a model use tools it was told not to.
        $calls = $mayUseTools ? $reply->calls : [];

        DB::transaction(function () use ($user, $conversation, $claim, $reply, $calls, $frame): void {
            $held = $this->held($conversation);

            // The person stopped it, started again, or signed out meanwhile.
            if ($held === null || $held->claim !== $claim) {
                return;
            }

            $held->messages()->create([
                'turn' => $held->turn,
                'kind' => AssistantMessageKind::Reply,
                'content' => [
                    'text' => $reply->text,
                    'calls' => array_map(fn (ToolCall $call): array => $call->toArray(), $calls),
                    'cut_short' => $reply->cutShort,
                    'declined' => $reply->declined,
                    'payload' => $calls === [] ? null : $reply->payload,
                    'frame' => $frame,
                ],
            ]);

            $waits = $this->run($user, $held, $calls);

            $this->release($held, match (true) {
                $waits => AssistantStatus::AwaitingApproval,
                $calls === [] => AssistantStatus::Ready,
                default => AssistantStatus::Working,
            });
        });
    }

    /**
     * Run what the model asked for, in order. What reads is run at once.
     * What drafts is set before the person, and waits.
     *
     * @param  list<ToolCall>  $calls
     * @return bool Whether something waits for the person.
     */
    private function run(User $user, AssistantConversation $conversation, array $calls): bool
    {
        $tools = $calls === [] ? [] : $this->toolbox->tools($user, $conversation->askedFrom(), $conversation->openAreas());
        $waits = false;

        foreach ($calls as $call) {
            $tool = $tools[$call->name] ?? null;
            $lookup = ['call_id' => $call->id, 'tool' => $call->name, 'label' => $tool === null ? null : $this->subject($tool)];

            if ($tool instanceof ProposesDraft && $tool->tier() === McpTier::Draft) {
                $proposal = $this->tools->propose($user, $tool, $call->arguments);

                if (! $proposal instanceof ToolResult) {
                    $conversation->messages()->create([
                        'turn' => $conversation->turn,
                        'kind' => AssistantMessageKind::Draft,
                        'decision' => AssistantDecision::Pending,
                        'content' => [...$lookup, 'arguments' => $call->arguments, 'proposal' => $proposal->toArray()],
                    ]);

                    $waits = true;

                    continue;
                }

                $result = $proposal;
            } else {
                $result = $this->look($user, $conversation, $tool, $call);
            }

            $conversation->messages()->create([
                'turn' => $conversation->turn,
                'kind' => AssistantMessageKind::Lookup,
                'content' => [...$lookup, 'answer' => $result->answer, 'is_error' => $result->isError],
            ]);
        }

        return $waits;
    }

    private function look(User $user, AssistantConversation $conversation, ?DonorOsTool $tool, ToolCall $call): ToolResult
    {
        return match (true) {
            $call->name === AssistantToolbox::OPEN_AREA => $this->openArea($user, $conversation, $call),
            $tool === null => ToolResult::error('There is no such tool here.'),
            // Nothing is saved for the assistant that a person was not shown.
            $tool->tier() === McpTier::Draft => ToolResult::error('This cannot be done from here.'),
            default => $this->tools->handle($user, $tool, $call->arguments),
        };
    }

    /**
     * What a tool looks at, for the line that says it did: its title less
     * the verb it begins with, as in "giving summary".
     */
    private function subject(DonorOsTool $tool): string
    {
        return Str::lower(Str::after($tool->title(), ' '));
    }

    /**
     * Add another area's tools to those the question may use, from the next
     * step on.
     */
    private function openArea(User $user, AssistantConversation $conversation, ToolCall $call): ToolResult
    {
        $area = AssistantArea::tryFrom((string) ($call->arguments['area'] ?? ''));
        $closed = $this->toolbox->closedAreas($user, $conversation->askedFrom(), $conversation->openAreas());

        if ($area === null || ! in_array($area, $closed, true)) {
            return ToolResult::error('Those tools are already open, or this person may not use them.');
        }

        $conversation->areas = [...$conversation->areas, $area->value];

        return new ToolResult("The tools of {$area->getLabel()} are open now.");
    }

    private function stall(AssistantConversation $conversation, string $claim, string $problem): void
    {
        DB::transaction(function () use ($conversation, $claim, $problem): void {
            $held = $this->held($conversation);

            if ($held?->claim === $claim) {
                $held->problem = Str::limit($problem, 250);
                $this->release($held, AssistantStatus::Stalled);
            }
        });
    }

    private function release(AssistantConversation $conversation, AssistantStatus $status): void
    {
        $conversation->fill(['status' => $status, 'claim' => null, 'claimed_until' => null])->save();
    }

    private function held(AssistantConversation $conversation): ?AssistantConversation
    {
        return AssistantConversation::query()->lockForUpdate()->find($conversation->id);
    }
}
