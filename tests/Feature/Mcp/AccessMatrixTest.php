<?php

declare(strict_types=1);

use App\Enums\McpOutcome;
use App\Enums\UserRole;
use App\Mcp\Prompts\BoardGivingSnapshotPrompt;
use App\Mcp\Prompts\DonorMeetingBriefPrompt;
use App\Mcp\Prompts\HelloDonorOsPrompt;
use App\Mcp\Prompts\LybuntOutreachPlanPrompt;
use App\Mcp\Prompts\PrepCheckBatchFromNotesPrompt;
use App\Mcp\Prompts\WeeklyStewardshipReviewPrompt;
use App\Mcp\Prompts\YearEndStewardshipAuditPrompt;
use App\Mcp\Resources\BatchResource;
use App\Mcp\Resources\ConventionsResource;
use App\Mcp\Resources\DonorResource;
use App\Mcp\Resources\OrganizationResource;
use App\Mcp\Servers\DonorOsServer;
use App\Mcp\Tools\AddGiftToDraftBatchTool;
use App\Mcp\Tools\CreateDonorTool;
use App\Mcp\Tools\FindLapsedDonorsTool;
use App\Mcp\Tools\GetBatchDetailTool;
use App\Mcp\Tools\GetDataHealthTool;
use App\Mcp\Tools\GetDonorProfileTool;
use App\Mcp\Tools\GetGiftDetailTool;
use App\Mcp\Tools\GetGivingSummaryTool;
use App\Mcp\Tools\GetStewardshipCuesTool;
use App\Mcp\Tools\ListBatchesTool;
use App\Mcp\Tools\ListDonorNotesTool;
use App\Mcp\Tools\ListFundsAndCampaignsTool;
use App\Mcp\Tools\ListGiftsTool;
use App\Mcp\Tools\LogDonorNoteTool;
use App\Mcp\Tools\SearchDonorsTool;
use App\Mcp\Tools\StageDraftBatchTool;
use App\Mcp\Tools\UpdateDonorContactTool;
use App\Models\McpAuditLog;
use App\Models\OrganizationSetting;
use App\Models\User;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Contracts\HasUriTemplate;
use Laravel\Mcp\Server\Resource;
use Laravel\Mcp\Server\Tool;
use Laravel\Passport\Passport;

/*
 * Who is offered what (RFC 003, section 2). Each line is written out from
 * the RFC rather than read from the classes, so a change to a tool's
 * abilities fails here until the RFC and this table agree.
 *
 * A primitive is offered when the person's role includes its abilities and
 * the token's scopes cover its tier: reading needs mcp:read, drafting needs
 * mcp:write as well.
 */

/**
 * @return array<class-string, array{tier: string, roles: list<UserRole>}>
 */
function expectedAccess(): array
{
    $everyone = [UserRole::Admin, UserRole::Development, UserRole::Finance, UserRole::Viewer];
    $recordKeepers = [UserRole::Admin, UserRole::Development, UserRole::Finance];
    $fundraisers = [UserRole::Admin, UserRole::Development];

    return [
        SearchDonorsTool::class => ['tier' => 'read', 'roles' => $recordKeepers],
        GetDonorProfileTool::class => ['tier' => 'read', 'roles' => $recordKeepers],
        ListDonorNotesTool::class => ['tier' => 'read', 'roles' => $recordKeepers],
        ListGiftsTool::class => ['tier' => 'read', 'roles' => $recordKeepers],
        GetGiftDetailTool::class => ['tier' => 'read', 'roles' => $recordKeepers],
        GetGivingSummaryTool::class => ['tier' => 'read', 'roles' => $everyone],
        FindLapsedDonorsTool::class => ['tier' => 'read', 'roles' => $everyone],
        GetStewardshipCuesTool::class => ['tier' => 'read', 'roles' => $everyone],
        GetDataHealthTool::class => ['tier' => 'read', 'roles' => $recordKeepers],
        ListFundsAndCampaignsTool::class => ['tier' => 'read', 'roles' => $everyone],
        ListBatchesTool::class => ['tier' => 'read', 'roles' => $recordKeepers],
        GetBatchDetailTool::class => ['tier' => 'read', 'roles' => $recordKeepers],
        CreateDonorTool::class => ['tier' => 'draft', 'roles' => $fundraisers],
        UpdateDonorContactTool::class => ['tier' => 'draft', 'roles' => $fundraisers],
        LogDonorNoteTool::class => ['tier' => 'draft', 'roles' => $fundraisers],
        StageDraftBatchTool::class => ['tier' => 'draft', 'roles' => $recordKeepers],
        AddGiftToDraftBatchTool::class => ['tier' => 'draft', 'roles' => $recordKeepers],

        OrganizationResource::class => ['tier' => 'read', 'roles' => $everyone],
        ConventionsResource::class => ['tier' => 'read', 'roles' => $everyone],
        DonorResource::class => ['tier' => 'read', 'roles' => $recordKeepers],
        BatchResource::class => ['tier' => 'read', 'roles' => $recordKeepers],

        HelloDonorOsPrompt::class => ['tier' => 'read', 'roles' => $everyone],
        DonorMeetingBriefPrompt::class => ['tier' => 'read', 'roles' => $recordKeepers],
        LybuntOutreachPlanPrompt::class => ['tier' => 'read', 'roles' => $everyone],
        BoardGivingSnapshotPrompt::class => ['tier' => 'read', 'roles' => $everyone],
        PrepCheckBatchFromNotesPrompt::class => ['tier' => 'draft', 'roles' => $recordKeepers],
        YearEndStewardshipAuditPrompt::class => ['tier' => 'read', 'roles' => $recordKeepers],
        WeeklyStewardshipReviewPrompt::class => ['tier' => 'read', 'roles' => $everyone],
    ];
}

/**
 * Assert that the server offers the primitive, or that it neither lists it
 * nor answers for it.
 *
 * @param  class-string  $class
 */
function assertOffered(string $class, bool $offered): void
{
    if (is_subclass_of($class, HasUriTemplate::class)) {
        $name = app($class)->name();
        $uri = app($class)->uriTemplate()->expand(['id' => 1]);

        if ($offered) {
            expect(resourceTemplateNames())->toContain($name);
            DonorOsServer::resource($class, ['id' => 1])->assertDontSee("Resource [{$uri}] not found.");

            return;
        }

        expect(resourceTemplateNames())->not->toContain($name);
        DonorOsServer::resource($class, ['id' => 1])->assertHasErrors(["Resource [{$uri}] not found."]);

        return;
    }

    $list = match (true) {
        is_subclass_of($class, Tool::class) => DonorOsServer::tools(),
        is_subclass_of($class, Resource::class) => DonorOsServer::resources(),
        default => DonorOsServer::prompts(),
    };

    if ($offered) {
        $list->assertRegistered($class);

        return;
    }

    $list->assertNotRegistered($class);

    match (true) {
        is_subclass_of($class, Tool::class) => DonorOsServer::tool($class)->assertNotRegistered(),
        is_subclass_of($class, Resource::class) => DonorOsServer::resource($class)->assertNotRegistered(),
        default => DonorOsServer::prompt($class)->assertNotRegistered(),
    };
}

/**
 * The resource templates the server lists to the person acting now. The
 * test client lists only plain resources, so this asks over HTTP.
 *
 * @return list<string>
 */
function resourceTemplateNames(): array
{
    return array_column(test()->withHeaders(['Accept' => 'application/json, text/event-stream'])
        ->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'resources/templates/list'])
        ->assertOk()
        ->json('result.resourceTemplates'), 'name');
}

dataset('connections', function (): Generator {
    foreach (UserRole::cases() as $role) {
        yield "{$role->value}, read only" => [$role, ['mcp:read']];
        yield "{$role->value}, read and draft" => [$role, ['mcp:read', 'mcp:write']];
    }
});

it('lists every primitive the server has', function (): void {
    expect(array_keys(expectedAccess()))->toEqualCanonicalizing([
        ...DonorOsServer::TOOLS,
        ...DonorOsServer::RESOURCES,
        ...DonorOsServer::PROMPTS,
    ]);
});

it('offers each role and scope exactly what RFC 003 lists', function (UserRole $role, array $scopes): void {
    Passport::actingAs(User::factory()->role($role)->create(), $scopes);

    foreach (expectedAccess() as $class => $expected) {
        $offered = in_array($role, $expected['roles'], true)
            && ($expected['tier'] === 'read' || in_array('mcp:write', $scopes, true));

        assertOffered($class, $offered);
    }
})->with('connections');

it('offers drafting to nobody while an admin limits connections to reading', function (): void {
    OrganizationSetting::factory()->create(['mcp_read_only' => true]);
    Passport::actingAs(User::factory()->create(), ['mcp:read', 'mcp:write']);

    foreach ([CreateDonorTool::class, UpdateDonorContactTool::class, LogDonorNoteTool::class, StageDraftBatchTool::class, AddGiftToDraftBatchTool::class, PrepCheckBatchFromNotesPrompt::class] as $draft) {
        assertOffered($draft, false);
    }

    assertOffered(SearchDonorsTool::class, true);
});

it('offers nothing to a deactivated user whose token still stands', function (): void {
    Passport::actingAs(User::factory()->deactivated()->create(), ['mcp:read']);

    foreach (array_keys(expectedAccess()) as $class) {
        assertOffered($class, false);
    }
});

it('checks again when a tool is reached, and records the refusal', function (): void {
    Passport::actingAs(User::factory()->viewer()->create(), ['mcp:read']);

    $response = app(SearchDonorsTool::class)->handle(new Request(['query' => 'Morales']));

    expect($response->isError())->toBeTrue()
        ->and((string) $response->content())->toBe('Your role, Viewer, does not include this.')
        ->and(McpAuditLog::query()->sole())
        ->name->toBe('search_donors')
        ->outcome->toBe(McpOutcome::Denied)
        ->arguments->toBe(['query' => '[text, 7 characters]']);
});
