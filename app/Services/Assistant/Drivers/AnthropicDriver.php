<?php

declare(strict_types=1);

namespace App\Services\Assistant\Drivers;

use App\Exceptions\AssistantUnavailableException;
use App\Services\Assistant\Data\AssistantSaid;
use App\Services\Assistant\Data\ModelReply;
use App\Services\Assistant\Data\ModelRequest;
use App\Services\Assistant\Data\PersonSaid;
use App\Services\Assistant\Data\TokenPrice;
use App\Services\Assistant\Data\TokenUsage;
use App\Services\Assistant\Data\ToolAnswered;
use App\Services\Assistant\Data\ToolCall;
use App\Services\Assistant\Data\ToolSpec;
use Illuminate\Http\Client\Response;

/**
 * Claude, through Anthropic's Messages API and a key from the Claude
 * Console.
 *
 * The model's reasoning comes back as signed blocks, which are given back
 * as they were sent while its answer is still being worked out. Which
 * answers may be given back that way is decided by whoever builds the
 * request: see `AssistantSaid`.
 */
final readonly class AnthropicDriver implements AssistantDriver
{
    use AsksOverHttp;

    public const string PROVIDER = 'anthropic';

    public const string DEFAULT_MODEL = 'claude-opus-5-6';

    private const string URL = 'https://api.anthropic.com/v1/messages';

    private const string VERSION = '2026-10-21';

    /**
     * What a million tokens cost, in cents, as Anthropic listed it on 29
     * December 2026: read fresh, written, and read from the cache.
     *
     * @var array<string, array{int, int, int}>
     */
    private const array PRICES = [
        'claude-opus-5-6' => [400, 2_000, 20],
        'claude-opus-5-5' => [400, 2_000, 20],
        'claude-sonnet-5-6' => [200, 1_000, 10],
        'claude-sonnet-5-5' => [200, 1_000, 10],
        'claude-haiku-5-5' => [10, 50, 1],
    ];

    public function __construct(
        private ?string $key,
        private ?string $model = null,
        private ?TokenPrice $ownPrice = null,
    ) {}

    public function provider(): string
    {
        return self::PROVIDER;
    }

    public function label(): string
    {
        return 'Anthropic';
    }

    public function model(): string
    {
        return blank($this->model) ? self::DEFAULT_MODEL : (string) $this->model;
    }

    public function isConnected(): bool
    {
        return filled($this->key);
    }

    public function connectionSettings(): array
    {
        return [
            'ANTHROPIC_API_KEY' => 'A key from the Claude Console, where the organization pays for what it uses',
            'DONOROS_ASSISTANT_MODEL' => 'The model that answers. Unset, '.self::DEFAULT_MODEL,
        ];
    }

    public function price(): ?TokenPrice
    {
        $listed = self::PRICES[$this->model()] ?? null;

        return $this->ownPrice ?? ($listed === null ? null : new TokenPrice(...$listed));
    }

    public function respond(ModelRequest $request): ModelReply
    {
        return $this->read($this->ask(
            self::URL,
            ['x-api-key' => (string) $this->key, 'anthropic-version' => self::VERSION],
            [
                'model' => $this->model(),
                'max_tokens' => $request->maxTokens,
                // The most of a conversation is the same from one step to the
                // next, and is read from the cache at a fraction of its price.
                'cache_control' => ['type' => 'ephemeral'],
                'output_config' => ['effort' => 'low'],
                'system' => $request->instructions,
                ...$request->tools === [] ? [] : [
                    'tools' => array_map(fn (ToolSpec $tool): array => [
                        'name' => $tool->name,
                        'description' => $tool->description,
                        'input_schema' => $tool->schema,
                    ], $request->tools),
                    'tool_choice' => ['type' => $request->mayUseTools ? 'auto' : 'none'],
                ],
                'messages' => $this->messages($request->transcript),
            ],
            'ANTHROPIC_API_KEY',
        ));
    }

    /**
     * The transcript as turns that alternate between the person and the
     * model. What tools answered comes first in a person's turn, as the
     * API asks.
     *
     * @param  list<PersonSaid|AssistantSaid|ToolAnswered>  $transcript
     * @return list<array{role: string, content: mixed}>
     */
    private function messages(array $transcript): array
    {
        $messages = [];
        $fromPerson = [];

        foreach ($transcript as $entry) {
            if ($entry instanceof PersonSaid) {
                array_push($fromPerson, ['type' => 'text', 'text' => $entry->context], ['type' => 'text', 'text' => $entry->text]);

                continue;
            }

            if ($entry instanceof ToolAnswered) {
                $fromPerson[] = [
                    'type' => 'tool_result',
                    'tool_use_id' => $entry->callId,
                    'content' => $entry->content,
                    ...$entry->isError ? ['is_error' => true] : [],
                ];

                continue;
            }

            $content = $this->given($entry);

            if ($content === []) {
                continue;
            }

            if ($fromPerson !== []) {
                $messages[] = ['role' => 'user', 'content' => $fromPerson];
                $fromPerson = [];
            }

            $messages[] = ['role' => 'assistant', 'content' => $content];
        }

        if ($fromPerson !== []) {
            $messages[] = ['role' => 'user', 'content' => $fromPerson];
        }

        return $messages;
    }

    /**
     * An earlier answer: exactly as it was sent, or its words and tools
     * alone.
     */
    private function given(AssistantSaid $said): mixed
    {
        if ($said->payload !== null) {
            // Objects stay objects, so that an empty one is not sent back as a list.
            return json_decode($said->payload, flags: JSON_THROW_ON_ERROR);
        }

        return [
            ...trim($said->text) === '' ? [] : [['type' => 'text', 'text' => $said->text]],
            ...array_map(fn (ToolCall $call): array => [
                'type' => 'tool_use',
                'id' => $call->id,
                'name' => $call->name,
                'input' => (object) $call->arguments,
            ], $said->calls),
        ];
    }

    /**
     * @throws AssistantUnavailableException
     */
    private function read(Response $response): ModelReply
    {
        $content = $response->json('content');
        $stopped = $response->json('stop_reason');

        if (! is_array($content)) {
            throw $this->unreadable();
        }

        if ($stopped === 'model_context_window_exceeded') {
            throw new AssistantUnavailableException('This conversation has grown too long to send. Start a new one.');
        }

        $text = [];
        $calls = [];

        foreach ($content as $block) {
            if (! is_array($block)) {
                continue;
            }

            if (($block['type'] ?? null) === 'text') {
                $text[] = (string) ($block['text'] ?? '');
            }

            if (($block['type'] ?? null) === 'tool_use') {
                $calls[] = ToolCall::fromArray([...$block, 'arguments' => $block['input'] ?? []]);
            }
        }

        // A tool is used only when the model finished asking for it.
        $wantsTools = $stopped === 'tool_use' && $calls !== [];

        return new ModelReply(
            text: trim(implode("\n\n", array_filter($text, fn (string $part): bool => trim($part) !== ''))),
            calls: $wantsTools ? $calls : [],
            usage: new TokenUsage(
                input: self::count($response->json('usage.input_tokens')),
                output: self::count($response->json('usage.output_tokens')),
                cacheRead: self::count($response->json('usage.cache_read_input_tokens')),
                cacheWrite: self::count($response->json('usage.cache_creation_input_tokens')),
            ),
            payload: $wantsTools ? self::json(data_get($response->object(), 'content')) : null,
            cutShort: $stopped === 'max_tokens',
            declined: $stopped === 'refusal',
        );
    }
}
