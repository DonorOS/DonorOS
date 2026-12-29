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
use Illuminate\Support\Str;

/**
 * Any server that speaks OpenAI's Chat Completions API: OpenAI itself, or
 * another provider or a model on the organization's own machine, by its
 * address.
 *
 * There is no model it uses unless told otherwise, and no price it knows,
 * because it cannot tell whose server it is.
 */
final readonly class OpenAiDriver implements AssistantDriver
{
    use AsksOverHttp;

    public const string PROVIDER = 'openai';

    public const string DEFAULT_BASE_URL = 'https://api.openai.com/v1';

    public function __construct(
        private ?string $key,
        private ?string $baseUrl = null,
        private ?string $model = null,
        private ?TokenPrice $ownPrice = null,
    ) {}

    public function provider(): string
    {
        return self::PROVIDER;
    }

    public function label(): string
    {
        if ($this->isOpenAi()) {
            return 'OpenAI';
        }

        $host = parse_url($this->baseUrl(), PHP_URL_HOST);

        return is_string($host) && $host !== '' ? $host : 'the AI server';
    }

    public function model(): string
    {
        return (string) $this->model;
    }

    public function isConnected(): bool
    {
        // A server of the organization's own may ask for no key.
        return filled($this->model) && (filled($this->key) || ! $this->isOpenAi());
    }

    public function connectionSettings(): array
    {
        return [
            'DONOROS_ASSISTANT_MODEL' => 'The model that answers, by the provider\'s name for it',
            'OPENAI_API_KEY' => 'A key from the provider. A server of your own may need none',
            'OPENAI_BASE_URL' => 'The server\'s address, when it is not OpenAI\'s',
        ];
    }

    public function price(): ?TokenPrice
    {
        return $this->ownPrice;
    }

    public function respond(ModelRequest $request): ModelReply
    {
        return $this->read($this->ask(
            $this->baseUrl().'/chat/completions',
            blank($this->key) ? [] : ['Authorization' => "Bearer {$this->key}"],
            [
                'model' => $this->model(),
                'max_completion_tokens' => $request->maxTokens,
                'messages' => [
                    ['role' => 'system', 'content' => $request->instructions],
                    ...$this->messages($request->transcript),
                ],
                ...$request->tools === [] ? [] : [
                    'tools' => array_map(fn (ToolSpec $tool): array => [
                        'type' => 'function',
                        'function' => [
                            'name' => $tool->name,
                            'description' => $tool->description,
                            'parameters' => $tool->schema,
                        ],
                    ], $request->tools),
                    'tool_choice' => $request->mayUseTools ? 'auto' : 'none',
                ],
            ],
            'OPENAI_API_KEY',
        ));
    }

    private function baseUrl(): string
    {
        return rtrim(blank($this->baseUrl) ? self::DEFAULT_BASE_URL : (string) $this->baseUrl, '/');
    }

    private function isOpenAi(): bool
    {
        return parse_url($this->baseUrl(), PHP_URL_HOST) === 'api.openai.com';
    }

    /**
     * @param  list<PersonSaid|AssistantSaid|ToolAnswered>  $transcript
     * @return list<array<string, mixed>>
     */
    private function messages(array $transcript): array
    {
        $messages = [];

        foreach ($transcript as $entry) {
            if ($entry instanceof PersonSaid) {
                $messages[] = ['role' => 'user', 'content' => "{$entry->context}\n\n{$entry->text}"];
            } elseif ($entry instanceof ToolAnswered) {
                $messages[] = ['role' => 'tool', 'tool_call_id' => $entry->callId, 'content' => $entry->content];
            } elseif (trim($entry->text) !== '' || $entry->calls !== []) {
                $messages[] = [
                    'role' => 'assistant',
                    'content' => trim($entry->text) === '' ? null : $entry->text,
                    ...$entry->calls === [] ? [] : ['tool_calls' => array_map(fn (ToolCall $call): array => [
                        'id' => $call->id,
                        'type' => 'function',
                        'function' => ['name' => $call->name, 'arguments' => self::json((object) $call->arguments)],
                    ], $entry->calls)],
                ];
            }
        }

        return $messages;
    }

    /**
     * @throws AssistantUnavailableException
     */
    private function read(Response $response): ModelReply
    {
        $message = $response->json('choices.0.message');
        $finished = $response->json('choices.0.finish_reason');

        if (! is_array($message)) {
            throw $this->unreadable();
        }

        $text = is_string($message['content'] ?? null) ? trim($message['content']) : '';
        $refusal = is_string($message['refusal'] ?? null) && $message['refusal'] !== '';
        $cutShort = $finished === 'length';
        $cached = self::count($response->json('usage.prompt_tokens_details.cached_tokens'));

        return new ModelReply(
            text: $text,
            calls: $cutShort ? [] : $this->calls($message['tool_calls'] ?? null),
            usage: new TokenUsage(
                input: max(0, self::count($response->json('usage.prompt_tokens')) - $cached),
                output: self::count($response->json('usage.completion_tokens')),
                cacheRead: $cached,
            ),
            cutShort: $cutShort,
            declined: $finished === 'content_filter' || ($refusal && $text === ''),
        );
    }

    /**
     * The tools the model asked for. What it would pass each comes as text,
     * and text that is not a JSON object is passed on as nothing, which the
     * tool then refuses in its own words.
     *
     * @return list<ToolCall>
     */
    private function calls(mixed $asked): array
    {
        $calls = [];

        foreach (is_array($asked) ? $asked : [] as $call) {
            $name = is_array($call) ? ($call['function']['name'] ?? null) : null;

            if (! is_array($call) || ! is_string($name) || $name === '') {
                continue;
            }

            $id = $call['id'] ?? null;
            $given = $call['function']['arguments'] ?? null;
            $arguments = is_string($given) ? json_decode($given, true) : $given;

            /** @var array<string, mixed> $arguments */
            $arguments = is_array($arguments) && ($arguments === [] || ! array_is_list($arguments)) ? $arguments : [];

            $calls[] = new ToolCall(
                // Some servers give a call no id, or one another provider would refuse.
                is_string($id) && preg_match('/^[a-zA-Z0-9_-]{1,64}$/', $id) === 1 ? $id : 'call_'.Str::random(24),
                $name,
                $arguments,
            );
        }

        return $calls;
    }
}
