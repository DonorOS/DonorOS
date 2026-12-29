<?php

declare(strict_types=1);

namespace Tests\Fixtures\Assistant;

use App\Services\Assistant\Data\ModelReply;
use App\Services\Assistant\Data\ModelRequest;
use App\Services\Assistant\Data\TokenPrice;
use App\Services\Assistant\Data\TokenUsage;
use App\Services\Assistant\Data\ToolCall;
use App\Services\Assistant\Data\ToolSpec;
use App\Services\Assistant\Drivers\AssistantDriver;
use Closure;
use LogicException;
use Throwable;

/**
 * An AI provider that answers from a script, and keeps what it was asked.
 * It stands for any provider in the tests of the assistant itself. The
 * drivers of real ones are held to `DriverConformance`.
 */
final class ScriptedAssistant implements AssistantDriver
{
    public const string PROVIDER = 'scripted';

    /**
     * @var list<ModelRequest>
     */
    public array $asked = [];

    public bool $connected = true;

    public ?TokenPrice $price;

    /**
     * @param  list<ModelReply|Throwable|Closure(ModelRequest): ModelReply>  $answers
     */
    public function __construct(
        private array $answers,
    ) {
        $this->price = new TokenPrice(400, 2_000, 20);
    }

    /**
     * An answer in words.
     */
    public static function says(string $text, bool $cutShort = false, bool $declined = false): ModelReply
    {
        return new ModelReply($text, [], new TokenUsage(input: 1_000, output: 100), cutShort: $cutShort, declined: $declined);
    }

    /**
     * An answer that asks for tools, by name, each with its arguments.
     *
     * @param  array<string, array<string, mixed>>  $tools
     */
    public static function uses(array $tools, string $text = ''): ModelReply
    {
        $calls = [];

        foreach ($tools as $name => $arguments) {
            $calls[] = new ToolCall('call_'.bin2hex(random_bytes(6)), $name, $arguments);
        }

        return new ModelReply($text, $calls, new TokenUsage(input: 1_000, output: 50), payload: '[{"type":"thinking"}]');
    }

    public function answer(ModelReply|Throwable|Closure ...$answers): void
    {
        array_push($this->answers, ...array_values($answers));
    }

    public function lastAsked(): ModelRequest
    {
        return $this->asked === [] ? throw new LogicException('Nothing was asked.') : $this->asked[array_key_last($this->asked)];
    }

    /**
     * The names of the tools the model was last offered.
     *
     * @return list<string>
     */
    public function offered(): array
    {
        return array_map(fn (ToolSpec $tool): string => $tool->name, $this->lastAsked()->tools);
    }

    public function provider(): string
    {
        return self::PROVIDER;
    }

    public function label(): string
    {
        return 'Scripted AI';
    }

    public function model(): string
    {
        return 'script-1';
    }

    public function isConnected(): bool
    {
        return $this->connected;
    }

    public function connectionSettings(): array
    {
        return ['SCRIPTED_KEY' => 'A key from nowhere'];
    }

    public function price(): ?TokenPrice
    {
        return $this->price;
    }

    public function respond(ModelRequest $request): ModelReply
    {
        $this->asked[] = $request;
        $answer = array_shift($this->answers) ?? throw new LogicException('The assistant asked more often than the test prepared for.');

        return match (true) {
            $answer instanceof Throwable => throw $answer,
            $answer instanceof Closure => $answer($request),
            default => $answer,
        };
    }
}
