<?php

declare(strict_types=1);

use App\Actions\Mcp\CreateMcpTokenAction;
use App\Enums\McpOutcome;
use App\Enums\McpTier;
use App\Enums\McpTokenLifetime;
use App\Enums\UserRole;
use App\Exceptions\AssistantUnavailableException;
use App\Filament\Pages\AiConnections;
use App\Models\McpAuditLog;
use App\Models\OrganizationSetting;
use App\Models\User;
use Filament\Notifications\Notification;
use Laravel\Passport\ClientRepository;
use Laravel\Passport\Passport;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Fixtures\Assistant\ScriptedAssistant;

/**
 * AI Connections, opened by a person on one of its tabs.
 */
function aiConnectionsPage(User $user, string $tab = 'connect'): Testable
{
    return Livewire::actingAs($user)->test(AiConnections::class, ['tab' => $tab]);
}

beforeEach(function (): void {
    $this->travelTo('2026-12-14 10:00:00');
    OrganizationSetting::factory()->create();
});

it('gives the address to connect to, and says when the person\'s AI first reached DonorOS', function (): void {
    $user = User::factory()->role(UserRole::Development)->create();

    aiConnectionsPage($user)
        ->assertSee(url('/mcp'))
        ->assertSee('Not connected yet')
        ->assertSee('claude mcp add --transport http donoros '.url('/mcp'))
        ->assertSee('/mcp__donoros__hello-donoros')
        ->assertDontSee('Connection verified');

    McpAuditLog::factory()->for($user)->create(['created_at' => now()->subMinutes(5)]);

    aiConnectionsPage($user)
        ->assertSee('Connection verified')
        ->assertSee('Your AI first reached DonorOS 5 minutes ago.');
});

it('says why a person cannot connect while AI connections are off', function (): void {
    OrganizationSetting::query()->update(['mcp_enabled' => false]);

    aiConnectionsPage(User::factory()->create())->assertSee('An admin has turned AI connections off.');
});

it('builds the playbook from the server\'s prompts that the person\'s role may use', function (UserRole $role, array $shown, array $hidden): void {
    $page = aiConnectionsPage(User::factory()->role($role)->create(), 'playbook');

    foreach ($shown as $prompt) {
        $page->assertSeeHtml("data-playbook-card=\"{$prompt}\"")->assertSee("/mcp__donoros__{$prompt}");
    }

    foreach ($hidden as $prompt) {
        $page->assertDontSeeHtml("data-playbook-card=\"{$prompt}\"");
    }
})->with([
    'development staff' => [UserRole::Development, ['hello-donoros', 'donor-meeting-brief', 'lybunt-outreach-plan', 'board-giving-snapshot', 'prep-check-batch-from-notes', 'year-end-stewardship-audit'], []],
    'viewer' => [UserRole::Viewer, ['hello-donoros', 'lybunt-outreach-plan', 'board-giving-snapshot'], ['donor-meeting-brief', 'prep-check-batch-from-notes', 'year-end-stewardship-audit']],
]);

it('shows each playbook card\'s message, what it touches, its badge, and what it asks for', function (): void {
    aiConnectionsPage(User::factory()->role(UserRole::Development)->create(), 'playbook')
        ->assertSeeInOrder([
            'Prepare a check batch from notes',
            'Draft-only',
            'Reads donors to match each gift. Drafts one unposted batch of draft gifts.',
            'Make a draft batch from today&#039;s checks:',
            '/mcp__donoros__prep-check-batch-from-notes',
            'Asks for',
            'notes',
        ], escape: false);
});

it('lists every tool in the reference, with why the person\'s AI may not use one', function (): void {
    aiConnectionsPage(User::factory()->viewer()->create(), 'playbook')
        ->assertSeeHtml('data-tool="search_donors"')
        ->assertSeeHtml('data-tool="add_gift_to_draft_batch"')
        ->assertSee('Not offered: Your role, Viewer, does not include this.')
        ->assertSee('Drafting is not offered: Your role, Viewer, can read but not draft.');
});

it('leaves drafting out of the playbook while the organization limits AI to reading', function (): void {
    OrganizationSetting::query()->update(['mcp_read_only' => true]);

    aiConnectionsPage(User::factory()->role(UserRole::Development)->create(), 'playbook')
        ->assertDontSeeHtml('data-playbook-card="prep-check-batch-from-notes"')
        ->assertSee('Drafting is not offered: An admin has limited AI connections to reading.');
});

it('shows the three tiers, with what is never offered to an AI', function (): void {
    aiConnectionsPage(User::factory()->create(), 'safety')
        ->assertSeeInOrder(['Reads', 'Search donors', 'Drafts for review', 'Stage a draft batch', 'Always with people', 'Closing and posting gift batches', 'Users, roles, and access']);
});

it('creates a token and shows it once', function (): void {
    $user = User::factory()->role(UserRole::Development)->create();

    // Passport stamps a token from the server's own clock, which a test cannot move.
    $earliest = new DateTimeImmutable('+30 days');
    $page = aiConnectionsPage($user, 'safety')
        ->callAction('createToken', data: ['name' => 'Claude Code on my laptop', 'tier' => McpTier::Draft->value, 'lifetime' => McpTokenLifetime::Month->value])
        ->assertHasNoFormErrors()
        ->assertSee('Copy your token for Claude Code on my laptop');
    $latest = new DateTimeImmutable('+30 days');

    $token = Passport::token()->newQuery()->sole();

    expect($token->user_id)->toBe($user->id)
        ->and($token->scopes)->toBe(['mcp:read', 'mcp:write'])
        ->and($token->expires_at?->getTimestamp())->toBeBetween($earliest->getTimestamp(), $latest->getTimestamp())
        ->and($page->get('newToken'))->toBeString()->not->toBeEmpty();

    $page->call('forgetNewToken')
        ->assertDontSee('Copy your token')
        ->assertSee('Claude Code on my laptop')
        ->assertSee('Personal access token');
});

it('offers a viewer a read-only token and no other', function (): void {
    aiConnectionsPage(User::factory()->viewer()->create(), 'safety')
        ->callAction('createToken', data: ['name' => 'My script', 'tier' => McpTier::Draft->value, 'lifetime' => McpTokenLifetime::Month->value])
        ->assertHasFormErrors(['tier']);

    expect(Passport::token()->newQuery()->exists())->toBeFalse();
});

it('lists a person\'s apps and tokens, when each was last used, and disconnects one', function (): void {
    $user = User::factory()->role(UserRole::Development)->create();
    $client = app(ClientRepository::class)->createAuthorizationCodeGrantClient('Claude', ['https://claude.ai/api/mcp/auth_callback'], confidential: false);
    $appToken = Passport::token()->newQuery()->forceCreate([
        'id' => 'app-token', 'user_id' => $user->id, 'client_id' => $client->id, 'scopes' => ['mcp:read'], 'revoked' => false, 'expires_at' => now()->addHour(),
    ]);
    $personal = app(CreateMcpTokenAction::class)->handle($user, 'Cursor', McpTier::Read, McpTokenLifetime::Year);
    // Passport stamps a token from the server's own clock, which a test cannot move, so the day it shows is set here.
    Passport::token()->newQuery()->whereKey($personal->accessTokenId)->update(['expires_at' => '2027-12-14 10:00:00']);
    McpAuditLog::factory()->for($user)->create(['client_id' => $client->id, 'token_id' => $appToken->id, 'created_at' => now()->subHours(3)]);
    $someoneElse = app(CreateMcpTokenAction::class)->handle(User::factory()->create(), 'Not mine', McpTier::Read, McpTokenLifetime::Year);

    aiConnectionsPage($user, 'safety')
        ->assertSeeInOrder(['Claude', 'Read only', 'App', 'Last used 3 hours ago'])
        ->assertSeeInOrder(['Cursor', 'Personal access token', 'Not used yet', 'Expires Dec 14, 2027'])
        ->assertDontSee('Not mine')
        ->callAction('revoke', arguments: ['kind' => 'app', 'key' => (string) $client->id])
        ->assertNotified('Claude is disconnected')
        ->assertDontSeeHtml('data-connection="Claude"');

    expect($appToken->refresh()->revoked)->toBeTrue()
        ->and(Passport::token()->newQuery()->whereKey($personal->accessTokenId)->value('revoked'))->toBeFalse()
        ->and(Passport::token()->newQuery()->whereKey($someoneElse->accessTokenId)->value('revoked'))->toBeFalse();
});

it('disconnects all of a person\'s connections, and leaves everyone else\'s', function (): void {
    $user = User::factory()->create();
    app(CreateMcpTokenAction::class)->handle($user, 'Cursor', McpTier::Read, McpTokenLifetime::Year);
    app(CreateMcpTokenAction::class)->handle($user, 'Claude Code', McpTier::Read, McpTokenLifetime::Year);
    $colleague = app(CreateMcpTokenAction::class)->handle(User::factory()->create(), 'Claude Code', McpTier::Read, McpTokenLifetime::Year);

    aiConnectionsPage($user, 'safety')
        ->callAction('revokeMine')
        ->assertNotified('2 connections disconnected')
        ->assertSee('No connections yet.');

    expect(Passport::token()->newQuery()->where('revoked', false)->sole()->id)->toBe($colleague->accessTokenId);
});

it('lets an admin set the organization\'s switches and disconnect everyone', function (): void {
    $admin = User::factory()->create();
    $colleague = app(CreateMcpTokenAction::class)->handle(User::factory()->create(), 'Claude Code', McpTier::Read, McpTokenLifetime::Year);

    aiConnectionsPage($admin, 'safety')
        ->callAction('switches', data: ['enabled' => true, 'read_only' => true])
        ->assertNotified('AI connections updated')
        ->assertSeeInOrder(['Drafting', 'Reading only'])
        ->callAction('revokeEveryone')
        ->assertNotified('One connection disconnected');

    expect(OrganizationSetting::query()->sole()->mcp_read_only)->toBeTrue()
        ->and(Passport::token()->newQuery()->whereKey($colleague->accessTokenId)->value('revoked'))->toBeTrue();
});

it('shows a person what their own connections did, and an admin what everyone\'s did', function (): void {
    $admin = User::factory()->create(['name' => 'Ada Admin']);
    $staff = User::factory()->role(UserRole::Development)->create(['name' => 'Dana Reyes']);
    McpAuditLog::factory()->for($staff)->create(['name' => 'create_donor', 'tier' => McpTier::Draft, 'outcome' => McpOutcome::Refused, 'message' => 'That email address is already on file for constituent 12.']);
    McpAuditLog::factory()->for($admin)->create(['name' => 'list_batches', 'connection_name' => 'ChatGPT']);

    aiConnectionsPage($staff, 'safety')
        ->assertSeeInOrder(['Recent AI activity', 'What your connections asked for lately.', 'Create donor', 'via Claude', 'already on file for constituent 12', 'Refused'])
        ->assertDontSee('via ChatGPT');

    aiConnectionsPage($admin, 'safety')
        ->assertSee('What every connection asked for lately.')
        ->assertSeeInOrder(['List gift batches', 'via ChatGPT', 'Ada Admin', 'Done'])
        ->assertSeeInOrder(['Create donor', 'Dana Reyes']);
});

it('opens on the Connect tab when the tab asked for is not one of its own', function (): void {
    aiConnectionsPage(User::factory()->create(), 'nonsense')
        ->assertSet('tab', 'connect')
        ->assertSee('Server address');
});

describe('the assistant', function (): void {
    it('is off until an admin turns it on, and says where what it reads goes', function (): void {
        $ai = scriptAssistant();
        OrganizationSetting::query()->update(['assistant_enabled' => false]);

        $page = Livewire::actingAs(User::factory()->create())
            ->test(AiConnections::class, ['tab' => 'assistant'])
            ->assertSeeHtml('data-assistant-status="off"')
            ->assertSee('Scripted AI is sent the question')
            ->assertDontSeeHtml('data-safety-tiers')
            ->assertSee('script-1');

        $page->callAction('assistant', data: ['enabled' => true, 'limit' => '25.00'])
            ->assertHasNoActionErrors()
            ->assertSeeHtml('data-assistant-status="on"')
            ->assertSee('Left of $25.00');

        expect(OrganizationSetting::query()->sole())
            ->assistant_enabled->toBeTrue()
            ->assistant_monthly_limit_cents->toBe(2_500);

        $ai->connected = false;
        $page->call('$refresh')
            ->assertSeeHtml('data-assistant-status="disconnected"')
            ->assertSee('SCRIPTED_KEY');
    });

    it('stays off, with the reason, while no provider is connected', function (): void {
        scriptAssistant()->connected = false;
        OrganizationSetting::query()->update(['assistant_enabled' => false]);

        Livewire::actingAs(User::factory()->create())
            ->test(AiConnections::class, ['tab' => 'assistant'])
            ->callAction('assistant', data: ['enabled' => true, 'limit' => null])
            ->assertNotified(Notification::make()->danger()->title('That could not be saved')->body('Connect Scripted AI on the server before you turn the assistant on.'));

        expect(OrganizationSetting::query()->sole()->assistant_enabled)->toBeFalse();
    });

    it('names a provider the server does not have', function (): void {
        scriptAssistant();
        config(['donoros.assistant.provider' => 'nobody']);

        Livewire::actingAs(User::factory()->create())
            ->test(AiConnections::class, ['tab' => 'assistant'])
            ->assertSee('DONOROS_ASSISTANT_PROVIDER names "nobody"')
            ->assertActionHidden('testAssistant');
    });

    it('tests the connection', function (): void {
        scriptAssistant(ScriptedAssistant::says('Ready'), new AssistantUnavailableException('Scripted AI did not accept the key.'));

        Livewire::actingAs(User::factory()->create())
            ->test(AiConnections::class, ['tab' => 'assistant'])
            ->callAction('testAssistant')
            ->assertNotified('The assistant is ready')
            ->callAction('testAssistant')
            ->assertNotified(Notification::make()->danger()->title('The test did not succeed')->body('Scripted AI did not accept the key.'));
    });

    it('shows every role what it does, and only an admin its provider and cost', function (UserRole $role, bool $manages): void {
        scriptAssistant();

        $page = Livewire::actingAs(User::factory()->role($role)->create())
            ->test(AiConnections::class, ['tab' => 'assistant'])
            ->assertSee('An assistant beside your work');

        if ($manages) {
            $page->assertSeeHtml('data-assistant-provider')->assertSeeHtml('data-assistant-usage');

            return;
        }

        $page->assertDontSeeHtml('data-assistant-provider')
            ->assertDontSeeHtml('data-assistant-usage');
    })->with([
        [UserRole::Admin, true],
        [UserRole::Development, false],
        [UserRole::Finance, false],
        [UserRole::Viewer, false],
    ]);
});
