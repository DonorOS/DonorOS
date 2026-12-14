<?php

declare(strict_types=1);

use App\Enums\McpScope;
use App\Enums\McpTier;
use App\Enums\UserRole;
use App\Mcp\Servers\DonorOsServer;
use App\Models\User;
use App\Services\Mcp\McpAccess;
use Laravel\Mcp\Server\Contracts\HasUriTemplate;
use Laravel\Mcp\Server\Primitive;

/*
 * docs/ai-connections.md is what people read before they connect. These
 * keep its tables to what the server offers, and to whom.
 */

function aiConnectionsGuide(): string
{
    return (string) file_get_contents(base_path('docs/ai-connections.md'));
}

/**
 * The guide's rows for tools and prompts: name, tier, and roles.
 *
 * @return array<string, array{tier: string, roles: string}>
 */
function guideRows(): array
{
    preg_match_all('/^\| `([a-z_-]+)` \| [^|]+ \| (Read|Draft) \| ([^|]+) \|$/m', aiConnectionsGuide(), $matches, PREG_SET_ORDER);

    return collect($matches)
        ->mapWithKeys(fn (array $row): array => [$row[1] => ['tier' => $row[2], 'roles' => trim($row[3])]])
        ->all();
}

/**
 * The roles whose read-and-draft connection may use a primitive, as the
 * guide writes them.
 */
function rolesAllowed(McpTier $tier, array $abilities): string
{
    $roles = array_values(array_filter(
        UserRole::cases(),
        fn (UserRole $role): bool => app(McpAccess::class)->refusalFor(User::factory()->role($role)->make(), [McpScope::Read, McpScope::Write], $tier, $abilities) === null,
    ));

    return count($roles) === count(UserRole::cases())
        ? 'All'
        : implode(', ', array_map(fn (UserRole $role): string => $role->name, $roles));
}

it('lists every tool and prompt the server has, with its tier and the roles that may use it', function (): void {
    $rows = guideRows();

    foreach ([...DonorOsServer::TOOLS, ...DonorOsServer::PROMPTS] as $class) {
        $primitive = app($class);

        expect($rows)->toHaveKey($primitive->name())
            ->and($rows[$primitive->name()])->toBe([
                'tier' => $primitive->tier() === McpTier::Read ? 'Read' : 'Draft',
                'roles' => rolesAllowed($primitive->tier(), $primitive->abilities()),
            ]);
    }

    expect(count($rows))->toBe(count(DonorOsServer::TOOLS) + count(DonorOsServer::PROMPTS));
});

it('names every resource the server has', function (): void {
    foreach (DonorOsServer::RESOURCES as $class) {
        /** @var Primitive $resource */
        $resource = app($class);
        $address = $resource instanceof HasUriTemplate
            ? (string) $resource->uriTemplate()
            : $resource->uri();

        expect(aiConnectionsGuide())->toContain("`{$address}`");
    }
});

it('lists what is never offered to an AI connection', function (): void {
    $neverOffered = (string) preg_replace('/\s+/', ' ', aiConnectionsGuide());

    foreach (DonorOsServer::ALWAYS_WITH_PEOPLE as $item) {
        expect(mb_strtolower($neverOffered))->toContain(mb_strtolower($item));
    }
});

it('explains each setting for AI connections where operators look', function (string $variable): void {
    expect((string) file_get_contents(base_path('docs/self-hosting.md')))->toContain("`{$variable}`")
        ->and((string) file_get_contents(base_path('.env.example')))->toContain("{$variable}=");
})->with(['DONOROS_MCP_REDIRECT_DOMAINS', 'PASSPORT_PRIVATE_KEY', 'PASSPORT_PUBLIC_KEY']);
