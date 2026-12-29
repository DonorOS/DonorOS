<?php

declare(strict_types=1);

use App\Contracts\Extensions\ContributesToAi;
use App\Contracts\Extensions\DonorOSExtension;
use App\Enums\McpOutcome;
use App\Enums\McpTier;
use App\Enums\UserRole;
use App\Filament\Pages\AiConnections;
use App\Mcp\Servers\DonorOsServer;
use App\Mcp\Tools\ListFundsAndCampaignsTool;
use App\Mcp\Tools\SearchDonorsTool;
use App\Models\Constituent;
use App\Models\McpAuditLog;
use App\Models\OrganizationSetting;
use App\Models\User;
use App\Services\Extensions\ExtensionProblems;
use App\Services\Extensions\ExtensionRegistry;
use App\Services\Mcp\ExtensionTools;
use Filament\Contracts\Plugin;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Passport\Passport;
use Livewire\Livewire;
use Tests\Fixtures\Extensions\SampleExtension;
use Tests\Fixtures\Extensions\SampleTool;
use Tests\Fixtures\Extensions\SampleWritingTool;

/*
 * The tools an extension adds to AI connections (RFC 002, section 3). Each
 * is offered, checked, and recorded as a tool of the core is, and reads:
 * what it writes is undone.
 */

beforeEach(function (): void {
    OrganizationSetting::factory()->create(['name' => 'Riverside Food Bank']);

    app(ExtensionRegistry::class)->register(new SampleExtension);
    config(['donoros.extensions.enabled' => ['sample']]);
});

/**
 * The names of the tools the server lists for the request.
 *
 * @return list<string>
 */
function toolsListed(): array
{
    return array_column(test()->withHeaders(['Accept' => 'application/json, text/event-stream'])
        ->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])
        ->assertOk()
        ->json('result.tools'), 'name');
}

/**
 * An extension that offers the tools it is given.
 *
 * @param  list<class-string>  $tools
 */
function extensionOffering(array $tools): DonorOSExtension
{
    return new class($tools) implements ContributesToAi, DonorOSExtension
    {
        /**
         * @param  list<class-string>  $tools
         */
        public function __construct(private readonly array $tools) {}

        public function slug(): string
        {
            return 'raffle';
        }

        public function name(): string
        {
            return 'Raffle';
        }

        public function version(): string
        {
            return '1.0.0';
        }

        public function description(): string
        {
            return 'Draws a winner.';
        }

        public function settingsUrl(): ?string
        {
            return null;
        }

        public function filamentPlugin(): ?Plugin
        {
            return null;
        }

        public function aiTools(): array
        {
            /** @phpstan-ignore return.type */
            return $this->tools;
        }
    };
}

it('offers an extension\'s tool to those who hold every ability it asks for', function (UserRole $role, bool $offered) {
    Passport::actingAs(User::factory()->role($role)->create(), ['mcp:read']);

    $listed = toolsListed();

    expect(in_array('sample_count_seats', $listed, true))->toBe($offered)
        ->and($listed)->toContain('list_funds_and_campaigns');

    $offered
        ? DonorOsServer::tools()->assertRegistered(SampleTool::class)
        : DonorOsServer::tools()->assertNotRegistered(SampleTool::class);
})->with([
    'admin' => [UserRole::Admin, true],
    'development, who holds the core\'s ability and the extension\'s' => [UserRole::Development, true],
    'finance, who holds the core\'s alone' => [UserRole::Finance, false],
    'viewer, who holds neither' => [UserRole::Viewer, false],
]);

it('lists an extension\'s tools after the core\'s', function () {
    Passport::actingAs(User::factory()->create(), ['mcp:read', 'mcp:write']);

    $listed = toolsListed();

    expect(array_slice($listed, -2))->toBe(['sample_count_seats', 'sample_rename_everyone'])
        ->and(array_slice($listed, 0, count(DonorOsServer::TOOLS)))
        ->toBe(array_map(fn (string $class): string => app($class)->name(), DonorOsServer::TOOLS));
});

it('offers none of an extension\'s tools while the extension is disabled', function () {
    config(['donoros.extensions.enabled' => []]);
    Passport::actingAs(User::factory()->create(), ['mcp:read']);

    expect(toolsListed())->not->toContain('sample_count_seats')
        ->and(DonorOsServer::everyTool())->toBe(DonorOsServer::TOOLS);
});

it('answers from an extension\'s tool, and records the request', function () {
    Constituent::factory()->count(3)->create();
    Passport::actingAs($user = User::factory()->role(UserRole::Development)->create(), ['mcp:read']);

    DonorOsServer::tool(SampleTool::class, ['hall' => 'east', 'note' => 'For the gala'])
        ->assertOk()
        ->assertStructuredContent([
            'hall' => 'east',
            'seats' => 42,
            'people' => 3,
            'ticket_cents' => 2500,
            'ticket_formatted' => '$25.00',
        ]);

    expect(McpAuditLog::query()->sole())
        ->user_id->toBe($user->id)
        ->name->toBe('sample_count_seats')
        ->tier->toBe(McpTier::Read)
        ->outcome->toBe(McpOutcome::Succeeded)
        ->arguments->toBe(['hall' => 'east', 'note' => '[text, 12 characters]']);
});

it('checks again when an extension\'s tool is reached, and records the refusal', function () {
    Passport::actingAs(User::factory()->finance()->create(), ['mcp:read']);

    $response = app(SampleTool::class)->handle(new Request(['hall' => 'east']));

    expect($response)->toBeInstanceOf(Response::class)
        ->and($response instanceof Response && $response->isError())->toBeTrue()
        ->and($response instanceof Response ? (string) $response->content() : null)->toBe('Your role, Finance, does not include this.')
        ->and(McpAuditLog::query()->sole())
        ->name->toBe('sample_count_seats')
        ->outcome->toBe(McpOutcome::Denied);
});

it('holds an extension\'s tool to reading, whatever its class says', function () {
    expect(app(SampleWritingTool::class)->tier())->toBe(McpTier::Read)
        ->and((new ReflectionMethod(SampleWritingTool::class, 'tier'))->isFinal())->toBeTrue()
        ->and((new ReflectionMethod(SampleWritingTool::class, 'handle'))->isFinal())->toBeTrue();
});

it('undoes whatever an extension\'s tool writes, and still records that it ran', function () {
    Constituent::factory()->count(2)->create(['first_name' => 'Ada']);
    Passport::actingAs(User::factory()->create(), ['mcp:read', 'mcp:write']);

    // Inside the tool the change is there to be read back. Once it has answered, it is not.
    DonorOsServer::tool(SampleWritingTool::class)->assertOk()->assertSee('Renamed 2, of whom 2 read back.');

    expect(Constituent::query()->pluck('first_name')->all())->toBe(['Ada', 'Ada'])
        ->and(McpAuditLog::query()->sole())
        ->name->toBe('sample_rename_everyone')
        ->outcome->toBe(McpOutcome::Succeeded);
});

it('sets aside an extension whose tool is not one an extension may add', function (string $tool) {
    app(ExtensionRegistry::class)->register(extensionOffering([$tool]));
    config(['donoros.extensions.enabled' => ['sample', 'raffle']]);

    expect(app(ExtensionTools::class)->classes())->toBe([SampleTool::class, SampleWritingTool::class])
        ->and(app(ExtensionRegistry::class)->isEnabled('raffle'))->toBeFalse()
        ->and(app(ExtensionProblems::class)->failures())->toHaveKey('raffle');
})->with([
    'a tool of the core, which may draft' => [SearchDonorsTool::class],
    'a tool of the package, which is not checked or recorded' => [Tool::class],
    'a tool named for another extension' => [SampleTool::class],
    'no class at all' => ['Raffle\Tools\DrawWinner'],
]);

it('names the extension beside its tools on the AI Connections page', function () {
    $this->actingAs(User::factory()->create());

    Livewire::test(AiConnections::class, ['tab' => 'playbook'])
        ->assertOk()
        ->assertSeeHtml('data-tool="sample_count_seats"')
        ->assertSeeHtml('data-tool-extension')
        ->assertSee('From Sample Extension');
});

it('says what is wrong with an extension\'s tools for the check, turned on or not', function (array $tools, array $problems) {
    config(['donoros.extensions.enabled' => []]);

    expect(app(ExtensionTools::class)->problemsWith(extensionOffering($tools)))->toBe($problems);
})->with([
    'tools named for it' => [[], []],
    'a tool of the core' => [
        [ListFundsAndCampaignsTool::class],
        ['The extension [raffle] offers an AI tool that does not extend App\Mcp\Tools\ExtensionTool.'],
    ],
    'a tool named for another extension' => [
        [SampleTool::class],
        ["An extension's AI tool is named by its slug, an underscore, and lowercase letters, digits, and underscores, such as [raffle_list]. [sample_count_seats] is not."],
    ],
]);
