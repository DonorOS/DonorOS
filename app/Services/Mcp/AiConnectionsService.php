<?php

declare(strict_types=1);

namespace App\Services\Mcp;

use App\Enums\Ability;
use App\Enums\McpScope;
use App\Enums\McpTier;
use App\Enums\McpTransport;
use App\Mcp\Prompts\DonorOsPrompt;
use App\Mcp\Servers\DonorOsServer;
use App\Mcp\Tools\DonorOsTool;
use App\Models\McpAuditLog;
use App\Models\User;
use App\Services\Mcp\Data\AiConnection;
use App\Services\Mcp\Data\PlaybookCard;
use App\Services\Mcp\Data\ToolReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Laravel\Mcp\Server\Primitive;
use Laravel\Passport\Client;
use Laravel\Passport\Passport;
use Laravel\Passport\Token;

/**
 * What the AI Connections page shows a person (RFC 003, section 7): how to
 * connect, what their AI may do for them, the connections they have, and
 * what those connections did. The playbook and the tool reference are read
 * from the server's own lists and the person's role, so they cannot drift
 * from what the server offers.
 */
final class AiConnectionsService
{
    /**
     * The name AI clients know the server by, which Claude Code puts in a
     * prompt's slash command.
     */
    public const string SERVER_KEY = 'donoros';

    public function __construct(
        private readonly McpAccess $access,
    ) {}

    public function serverUrl(): string
    {
        return url('/mcp');
    }

    /**
     * When the person's AI first reached DonorOS, or null if it never has.
     */
    public function firstConnectedAt(User $user): ?CarbonImmutable
    {
        $at = McpAuditLog::query()
            ->where('user_id', $user->id)
            ->where('transport', '!=', McpTransport::App)
            ->min('created_at');

        return $at === null ? null : CarbonImmutable::parse((string) $at);
    }

    /**
     * Whether the person's AI could draft through a read-and-draft
     * connection, and if not, why.
     */
    public function draftRefusal(User $user): ?string
    {
        return $this->access->draftRefusal($user);
    }

    /**
     * Whether the person could connect at all, and if not, why.
     */
    public function connectRefusal(User $user): ?string
    {
        return $this->access->refusalFor($user, [McpScope::Read], McpTier::Read);
    }

    /**
     * The prompts this person's AI may run with a read-and-draft connection,
     * in the server's order.
     *
     * @return Collection<int, PlaybookCard>
     */
    public function playbook(User $user): Collection
    {
        return collect(DonorOsServer::PROMPTS)
            ->map(fn (string $class): DonorOsPrompt => app($class))
            ->filter(fn (DonorOsPrompt $prompt): bool => $this->refusal($user, $prompt->tier(), $prompt->abilities()) === null)
            ->map(fn (DonorOsPrompt $prompt): PlaybookCard => new PlaybookCard(
                name: $prompt->name(),
                title: $prompt->title(),
                description: $prompt->description(),
                tier: $prompt->tier(),
                touches: $prompt->touches(),
                example: $prompt->example(),
                command: '/mcp__'.self::SERVER_KEY.'__'.$prompt->name(),
                arguments: array_values(array_map(fn ($argument): array => [
                    'name' => $argument->name,
                    'description' => $argument->description,
                    'required' => $argument->required,
                ], $prompt->arguments())),
            ))
            ->values();
    }

    /**
     * Every tool the server has, those of enabled extensions after the
     * core's, with whether this person's AI may use it.
     *
     * @return Collection<int, ToolReference>
     */
    public function tools(User $user): Collection
    {
        $owners = app(ExtensionTools::class)->owners();

        return collect(DonorOsServer::everyTool())
            ->map(fn (string $class): DonorOsTool => app($class))
            ->map(function (DonorOsTool $tool) use ($user, $owners): ToolReference {
                /** @var array{inputSchema: array{properties?: array<string, array{description?: string}>|object, required?: list<string>}} $definition */
                $definition = $tool->toArray();
                $properties = (array) ($definition['inputSchema']['properties'] ?? []);
                $required = $definition['inputSchema']['required'] ?? [];

                return new ToolReference(
                    name: $tool->name(),
                    title: $tool->title(),
                    description: $tool->description(),
                    tier: $tool->tier(),
                    arguments: array_values(collect($properties)
                        ->map(fn (mixed $property, string $name): array => [
                            'name' => $name,
                            'description' => is_array($property) ? (string) ($property['description'] ?? '') : '',
                            'required' => in_array($name, $required, true),
                        ])
                        ->all()),
                    refusal: $this->refusal($user, $tool->tier(), $tool->abilities()),
                    extension: $owners[$tool->name()] ?? null,
                );
            })
            ->values();
    }

    /**
     * The person's connections that still work: each app they approved,
     * and each personal access token, the latest first.
     *
     * @return Collection<int, AiConnection>
     */
    public function connections(User $user): Collection
    {
        $now = now();
        $lastUsed = McpAuditLog::query()
            ->where('user_id', $user->id)
            ->toBase()
            ->selectRaw('token_id, client_id, max(created_at) as last_used_at')
            ->groupBy('token_id', 'client_id')
            ->get();
        $byToken = $lastUsed->whereNotNull('token_id')->pluck('last_used_at', 'token_id');
        $byClient = $lastUsed->whereNotNull('client_id')->groupBy('client_id')->map(fn (Collection $rows): mixed => $rows->max('last_used_at'));

        /** @var Collection<int, Token> $tokens */
        $tokens = Passport::token()->newQuery()
            ->with('client')
            ->where('user_id', $user->id)
            ->where('revoked', false)
            ->where(fn (Builder $query) => $query
                ->where('expires_at', '>', $now)
                ->orWhereHas('refreshToken', fn (Builder $refresh) => $refresh->where('revoked', false)->where('expires_at', '>', $now)))
            ->orderByDesc('created_at')
            ->get();

        $personal = $tokens
            ->filter(fn (Token $token): bool => $token->client instanceof Client && $token->client->hasGrantType('personal_access'))
            ->map(fn (Token $token): AiConnection => new AiConnection(
                kind: 'token',
                key: (string) $token->id,
                name: (string) ($token->name ?? 'Personal access token'),
                tier: $this->tierOf($token),
                since: CarbonImmutable::parse((string) $token->created_at),
                expiresAt: $token->expires_at === null ? null : CarbonImmutable::parse((string) $token->expires_at),
                lastUsedAt: $this->parse($byToken->get($token->id)),
            ));

        $apps = $tokens
            ->reject(fn (Token $token): bool => ! $token->client instanceof Client || $token->client->hasGrantType('personal_access'))
            ->groupBy('client_id')
            ->map(function (Collection $clientTokens, string $clientId) use ($byClient): AiConnection {
                /** @var Token $latest */
                $latest = $clientTokens->first();

                return new AiConnection(
                    kind: 'app',
                    key: $clientId,
                    name: (string) ($latest->client->name ?? 'AI app'),
                    tier: $this->tierOf($latest),
                    since: CarbonImmutable::parse((string) $clientTokens->min('created_at')),
                    expiresAt: null,
                    lastUsedAt: $this->parse($byClient->get($clientId)),
                );
            })
            ->values();

        return $apps->concat($personal->values())->values();
    }

    /**
     * What AI connections did lately: the person's own, or everyone's for
     * someone who may manage settings.
     *
     * @return Collection<int, McpAuditLog>
     */
    public function activity(User $user, bool $everyone, int $limit = 25): Collection
    {
        return McpAuditLog::query()
            ->with('user')
            ->when(! $everyone, fn (Builder $query) => $query->where('user_id', $user->id))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit($limit)
            ->get()
            ->toBase();
    }

    /**
     * The title of each tool, prompt, and resource, under the name the audit
     * log keeps it by.
     *
     * @return array<string, string>
     */
    public function titles(): array
    {
        return collect([...DonorOsServer::everyTool(), ...DonorOsServer::PROMPTS, ...DonorOsServer::RESOURCES])
            ->mapWithKeys(function (string $class): array {
                /** @var Primitive $primitive */
                $primitive = app($class);

                return [$primitive->name() => $primitive->title()];
            })
            ->all();
    }

    /**
     * Why a read-and-draft connection of this person may not use something,
     * or null when it may.
     *
     * @param  list<Ability|string>  $abilities
     */
    private function refusal(User $user, McpTier $tier, array $abilities): ?string
    {
        return $this->access->refusalFor($user, [McpScope::Read, McpScope::Write], $tier, $abilities);
    }

    private function tierOf(Token $token): McpTier
    {
        return in_array(McpScope::Write->value, $token->scopes ?? [], true) ? McpTier::Draft : McpTier::Read;
    }

    private function parse(mixed $at): ?CarbonImmutable
    {
        return $at === null ? null : CarbonImmutable::parse((string) $at);
    }
}
