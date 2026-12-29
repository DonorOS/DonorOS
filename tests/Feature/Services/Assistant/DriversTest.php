<?php

declare(strict_types=1);

use App\Enums\AssistantArea;
use App\Exceptions\AssistantUnavailableException;
use App\Services\Assistant\AssistantDrivers;
use App\Services\Assistant\Data\AssistantSaid;
use App\Services\Assistant\Data\AssistantScreen;
use App\Services\Assistant\Data\ModelRequest;
use App\Services\Assistant\Data\PersonSaid;
use App\Services\Assistant\Data\TokenPrice;
use App\Services\Assistant\Data\TokenUsage;
use App\Services\Assistant\Data\ToolAnswered;
use App\Services\Assistant\Data\ToolCall;
use App\Services\Assistant\Data\ToolSpec;
use App\Services\Assistant\Drivers\AnthropicDriver;
use App\Services\Assistant\Drivers\AssistantDriver;
use App\Services\Assistant\Drivers\OpenAiDriver;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/*
 * The two drivers of the core. Each turns the same conversation into its
 * provider's request, reads its provider's answer, and says what went wrong
 * in words that are safe to show. Nothing here reaches a provider.
 */

const SECRET_KEY = 'sk-do-not-show-this';

/**
 * @param  list<PersonSaid|AssistantSaid|ToolAnswered>|null  $transcript
 */
function modelRequest(?array $transcript = null, bool $mayUseTools = true): ModelRequest
{
    return new ModelRequest(
        instructions: 'Be brief.',
        tools: [new ToolSpec('get_donor_profile', 'One donor.', ['type' => 'object', 'properties' => (object) ['donor_id' => ['type' => 'integer']]])],
        transcript: $transcript ?? [new PersonSaid('Who is this?', 'On a profile.')],
        screen: new AssistantScreen(AssistantArea::People, 'Elena Morales', 'constituent', 7),
        mayUseTools: $mayUseTools,
    );
}

/**
 * A question that took two lookups, the second refused, and was answered.
 *
 * @return list<PersonSaid|AssistantSaid|ToolAnswered>
 */
function askedAndLookedUp(?string $payload = null): array
{
    return [
        new PersonSaid('Who is this?', 'On a profile.'),
        new AssistantSaid('Let me look.', [new ToolCall('call_1', 'get_donor_profile', ['donor_id' => 7]), new ToolCall('call_2', 'get_donor_profile', [])], $payload),
        new ToolAnswered('call_1', 'get_donor_profile', '{"name":"Elena"}'),
        new ToolAnswered('call_2', 'get_donor_profile', 'The donor id is required.', isError: true),
    ];
}

/**
 * @return array<string, mixed>
 */
function sentTo(string $url): array
{
    $sent = [];
    Http::assertSent(function (Request $request) use ($url, &$sent): bool {
        $sent = json_decode($request->body(), true);

        return $request->url() === $url;
    });

    return $sent;
}

function anthropic(?string $model = null): AnthropicDriver
{
    return new AnthropicDriver(SECRET_KEY, $model);
}

function openAi(?string $baseUrl = null, ?string $key = SECRET_KEY): OpenAiDriver
{
    return new OpenAiDriver($key, $baseUrl, 'example-model');
}

describe('Anthropic', function (): void {
    it('asks as the Messages API wants to be asked', function (): void {
        Http::fake(['api.anthropic.com/*' => Http::response(['content' => [['type' => 'text', 'text' => 'Elena.']], 'stop_reason' => 'end_turn'])]);

        anthropic()->respond(modelRequest());

        Http::assertSent(fn (Request $request): bool => $request->hasHeader('x-api-key', SECRET_KEY) && $request->hasHeader('anthropic-version', '2026-10-21'));

        expect(sentTo('https://api.anthropic.com/v1/messages'))
            ->toMatchArray([
                'model' => 'claude-opus-5-6',
                'system' => 'Be brief.',
                'tool_choice' => ['type' => 'auto'],
                'messages' => [['role' => 'user', 'content' => [['type' => 'text', 'text' => 'On a profile.'], ['type' => 'text', 'text' => 'Who is this?']]]],
            ])
            ->not->toHaveKeys(['temperature', 'top_p', 'top_k', 'thinking']);
    });

    it('answers every tool in one turn, ahead of what the person says next', function (): void {
        Http::fake(['api.anthropic.com/*' => Http::response(['content' => [], 'stop_reason' => 'end_turn'])]);

        anthropic()->respond(modelRequest([...askedAndLookedUp(), new PersonSaid('Never mind.', 'On Home.')]));

        $messages = sentTo('https://api.anthropic.com/v1/messages')['messages'];

        expect(array_column($messages, 'role'))->toBe(['user', 'assistant', 'user'])
            ->and(array_column($messages[2]['content'], 'type'))->toBe(['tool_result', 'tool_result', 'text', 'text'])
            ->and($messages[2]['content'][0])->toBe(['type' => 'tool_result', 'tool_use_id' => 'call_1', 'content' => '{"name":"Elena"}'])
            ->and($messages[2]['content'][1]['is_error'])->toBeTrue();
    });

    it('gives an answer back exactly as it came, with its reasoning and its empty objects', function (): void {
        $content = '[{"type":"thinking","thinking":"","signature":"c2ln"},{"type":"tool_use","id":"toolu_1","name":"get_donor_profile","input":{}}]';

        Http::fake(['api.anthropic.com/*' => Http::sequence()
            ->push('{"content":'.$content.',"stop_reason":"tool_use"}')
            ->push(['content' => [['type' => 'text', 'text' => 'Done.']], 'stop_reason' => 'end_turn'])]);

        $reply = anthropic()->respond(modelRequest());

        expect($reply->payload)->toBe($content)
            ->and($reply->calls)->toEqual([new ToolCall('toolu_1', 'get_donor_profile', [])]);

        anthropic()->respond(modelRequest([
            new PersonSaid('Who is this?', 'On a profile.'),
            new AssistantSaid($reply->text, $reply->calls, $reply->payload),
            new ToolAnswered('toolu_1', 'get_donor_profile', '{}'),
        ]));

        expect(Http::recorded()->last()[0]->body())->toContain('"content":'.$content);
    });

    it('writes a call with no arguments as an empty object', function (): void {
        Http::fake(['api.anthropic.com/*' => Http::response(['content' => [], 'stop_reason' => 'end_turn'])]);

        anthropic()->respond(modelRequest(askedAndLookedUp()));

        expect(Http::recorded()->last()[0]->body())->toContain('"id":"call_2","name":"get_donor_profile","input":{}');
    });

    it('runs no tool of an answer that was cut short', function (): void {
        Http::fake(['api.anthropic.com/*' => Http::response([
            'content' => [['type' => 'text', 'text' => 'I will'], ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'get_donor_profile', 'input' => []]],
            'stop_reason' => 'max_tokens',
        ])]);

        $reply = anthropic()->respond(modelRequest());

        expect($reply->calls)->toBe([])->and($reply->cutShort)->toBeTrue()->and($reply->text)->toBe('I will');
    });

    it('says when the provider would not answer', function (): void {
        Http::fake(['api.anthropic.com/*' => Http::response(['content' => [], 'stop_reason' => 'refusal'])]);

        expect(anthropic()->respond(modelRequest())->declined)->toBeTrue();
    });

    it('counts what was read from and written to the cache apart', function (): void {
        Http::fake(['api.anthropic.com/*' => Http::response(['content' => [], 'stop_reason' => 'end_turn', 'usage' => [
            'input_tokens' => 10, 'output_tokens' => 20, 'cache_read_input_tokens' => 30, 'cache_creation_input_tokens' => 40,
        ]])]);

        expect(anthropic()->respond(modelRequest())->usage)->toEqual(new TokenUsage(10, 20, 30, 40));
    });

    it('knows the price of the models it lists, and of no other', function (): void {
        expect(anthropic()->price())->toEqual(new TokenPrice(400, 2_000, 20))
            ->and(anthropic('claude-haiku-5-5')->price())->toEqual(new TokenPrice(10, 50, 1))
            ->and(anthropic('claude-next')->price())->toBeNull()
            ->and(new AnthropicDriver(null)->isConnected())->toBeFalse();
    });
});

describe('a server that speaks Chat Completions', function (): void {
    it('asks as the API wants to be asked', function (): void {
        Http::fake(['api.openai.com/*' => Http::response(['choices' => [['message' => ['content' => 'Elena.'], 'finish_reason' => 'stop']]])]);

        $reply = openAi()->respond(modelRequest([...askedAndLookedUp(), new PersonSaid('Never mind.', 'On Home.')]));

        Http::assertSent(fn (Request $request): bool => $request->hasHeader('Authorization', 'Bearer '.SECRET_KEY));

        $sent = sentTo('https://api.openai.com/v1/chat/completions');

        expect($reply->text)->toBe('Elena.')
            ->and($sent['model'])->toBe('example-model')
            ->and($sent['tool_choice'])->toBe('auto')
            ->and($sent['tools'][0]['function']['name'])->toBe('get_donor_profile')
            ->and($sent)->toHaveKey('max_completion_tokens')->not->toHaveKeys(['max_tokens', 'temperature'])
            ->and(array_column($sent['messages'], 'role'))->toBe(['system', 'user', 'assistant', 'tool', 'tool', 'user'])
            ->and($sent['messages'][1]['content'])->toBe("On a profile.\n\nWho is this?")
            ->and($sent['messages'][2]['tool_calls'][0])->toBe(['id' => 'call_1', 'type' => 'function', 'function' => ['name' => 'get_donor_profile', 'arguments' => '{"donor_id":7}']])
            ->and($sent['messages'][2]['tool_calls'][1]['function']['arguments'])->toBe('{}');
    });

    it('reads the tools it asks for, however loosely they are written', function (): void {
        Http::fake(['api.openai.com/*' => Http::response(['choices' => [['finish_reason' => 'tool_calls', 'message' => ['content' => null, 'tool_calls' => [
            ['id' => 'call_a', 'function' => ['name' => 'get_donor_profile', 'arguments' => '{"donor_id":7}']],
            ['id' => 'call b!', 'function' => ['name' => 'get_donor_profile', 'arguments' => 'not json']],
            ['function' => ['name' => '']],
        ]]]]])]);

        $calls = openAi()->respond(modelRequest())->calls;

        expect($calls)->toHaveCount(2)
            ->and($calls[0])->toEqual(new ToolCall('call_a', 'get_donor_profile', ['donor_id' => 7]))
            ->and($calls[1]->id)->toMatch('/^call_\w{24}$/')
            ->and($calls[1]->arguments)->toBe([]);
    });

    it('reaches a server of the organization\'s own, with no key', function (): void {
        Http::fake(['localhost:11434/*' => Http::response(['choices' => [['message' => ['content' => 'Hi.'], 'finish_reason' => 'stop']]])]);

        $driver = openAi('http://localhost:11434/v1/', key: null);
        $driver->respond(modelRequest());

        Http::assertSent(fn (Request $request): bool => $request->url() === 'http://localhost:11434/v1/chat/completions' && ! $request->hasHeader('Authorization'));

        expect($driver->label())->toBe('localhost')->and($driver->isConnected())->toBeTrue();
    });

    it('needs a model, and a key for OpenAI itself', function (): void {
        expect(new OpenAiDriver(SECRET_KEY)->isConnected())->toBeFalse()
            ->and(openAi(key: null)->isConnected())->toBeFalse()
            ->and(openAi()->isConnected())->toBeTrue()
            ->and(openAi()->price())->toBeNull();
    });

    it('takes what was read from the cache out of what was read fresh', function (): void {
        Http::fake(['api.openai.com/*' => Http::response([
            'choices' => [['message' => ['content' => 'Hi.'], 'finish_reason' => 'stop']],
            'usage' => ['prompt_tokens' => 100, 'completion_tokens' => 20, 'prompt_tokens_details' => ['cached_tokens' => 60]],
        ])]);

        expect(openAi()->respond(modelRequest())->usage)->toEqual(new TokenUsage(input: 40, output: 20, cacheRead: 60));
    });
});

dataset('drivers', [
    'Anthropic' => [fn (): AssistantDriver => anthropic(), 'ANTHROPIC_API_KEY'],
    'Chat Completions' => [fn (): AssistantDriver => openAi(), 'OPENAI_API_KEY'],
]);

it('turns tools off for the last step, and still says what they are', function (AssistantDriver $driver): void {
    Http::fake(['*' => Http::response(['content' => [], 'choices' => [['message' => ['content' => 'Hi.']]]])]);

    $driver->respond(modelRequest(mayUseTools: false));

    $sent = json_decode(Http::recorded()->last()[0]->body(), true);

    expect($sent['tools'])->toHaveCount(1)->and(json_encode($sent['tool_choice']))->toContain('none');
})->with('drivers');

it('says what went wrong in words that are safe to show', function (AssistantDriver $driver, string $variable, int $status, array $body, string $expected): void {
    Log::spy();
    Http::fake(['*' => Http::response($body, $status)]);

    $message = null;

    try {
        $driver->respond(modelRequest());
    } catch (AssistantUnavailableException $exception) {
        $message = $exception->getMessage();
    }

    expect($message)->toContain(str_replace('KEY', $variable, $expected))
        ->not->toContain(SECRET_KEY)
        ->not->toContain('Elena Morales');

    Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $said, array $context): bool => ! str_contains((string) json_encode([$said, $context]), 'Elena Morales'));
})->with('drivers')->with([
    'a key it does not take' => [401, ['error' => ['message' => 'invalid key for Elena Morales']], 'did not accept the key in KEY'],
    'a model it does not offer' => [404, [], 'DONOROS_ASSISTANT_MODEL'],
    'no credit left' => [400, ['error' => ['type' => 'invalid_request_error', 'message' => 'Your credit balance is too low']], 'no credit left'],
    'a quota used up' => [429, ['error' => ['code' => 'insufficient_quota']], 'no credit left'],
    'too many requests' => [429, [], 'limiting requests just now'],
    'a conversation that is too long' => [413, [], 'grown too long'],
    'a provider that is down' => [529, [], 'is not answering just now'],
    'a request it refuses' => [400, ['error' => ['message' => 'messages.1: Elena Morales']], 'would not take the request'],
    'a redirect, which is not followed' => [302, [], 'would not take the request'],
]);

it('says when the provider cannot be reached, or sends what cannot be read', function (AssistantDriver $driver): void {
    Http::fake(['*' => Http::sequence()->pushFailedConnection()->push('<html>')]);

    expect(fn () => $driver->respond(modelRequest()))->toThrow(AssistantUnavailableException::class, 'could not be reached')
        ->and(fn () => $driver->respond(modelRequest()))->toThrow(AssistantUnavailableException::class, 'could not read');
})->with('drivers');

it('names the variables that connect it', function (AssistantDriver $driver, string $variable): void {
    expect($driver->connectionSettings())->toHaveKeys([$variable, 'DONOROS_ASSISTANT_MODEL']);
})->with('drivers');

it('estimates a request to the millionth of a dollar, rounded up', function (): void {
    $price = new TokenPrice(inputCents: 400, outputCents: 2_000, cacheReadCents: 20);

    // $4 a million read, $20 written, $0.20 from the cache, $5 to it.
    expect($price->estimate(new TokenUsage(input: 1_000_000)))->toBe(4_000_000)
        ->and($price->estimate(new TokenUsage(output: 1_000_000)))->toBe(20_000_000)
        ->and($price->estimate(new TokenUsage(cacheRead: 1_000_000)))->toBe(200_000)
        ->and($price->estimate(new TokenUsage(cacheWrite: 1_000_000)))->toBe(5_000_000)
        ->and($price->estimate(new TokenUsage(cacheRead: 1)))->toBe(1)
        ->and($price->estimate(new TokenUsage))->toBe(0);
});

it('takes the provider, the model, and the price from the environment', function (): void {
    config(['donoros.assistant.provider' => 'openai', 'donoros.assistant.model' => 'example', 'services.openai.key' => SECRET_KEY]);

    expect(app(AssistantDrivers::class)->current())->provider()->toBe('openai')->price()->toBeNull();

    config(['donoros.assistant.input_price' => '2.50', 'donoros.assistant.output_price' => '10']);

    expect(app(AssistantDrivers::class)->current()->price())->toEqual(new TokenPrice(250, 1_000, 250));

    config(['donoros.assistant.provider' => 'nobody']);

    expect(fn () => app(AssistantDrivers::class)->current())->toThrow(InvalidArgumentException::class, 'anthropic or openai');
});
