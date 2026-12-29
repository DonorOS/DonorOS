<?php

declare(strict_types=1);

use App\Enums\AssistantArea;
use App\Enums\McpTier;
use App\Enums\UserRole;
use App\Mcp\Contracts\ProposesDraft;
use App\Mcp\Servers\DonorOsServer;
use App\Mcp\Tools\DonorOsTool;
use App\Models\User;
use App\Services\Assistant\AssistantToolbox;
use App\Services\Assistant\Data\AssistantScreen;
use App\Services\Extensions\ExtensionRegistry;
use Tests\Fixtures\Extensions\SampleExtension;

/*
 * Which tools a question is given. A tool is the same class an AI
 * connection calls, so what is held to here is only the choice of them.
 */

beforeEach(function (): void {
    scriptAssistant();
});

/**
 * @param  list<AssistantArea>  $areas
 * @return list<string>
 */
function toolsFor(UserRole $role, AssistantScreen $screen, array $areas = []): array
{
    $names = array_keys(app(AssistantToolbox::class)->tools(User::factory()->role($role)->create(), $screen, $areas ?: [$screen->area]));
    sort($names);

    return $names;
}

it('gives every tool of the core to some area, and names none that is not offered', function (): void {
    $given = array_merge(...array_map(fn (AssistantArea $area): array => $area->tools(), AssistantArea::cases()));

    expect(array_values(array_diff(DonorOsServer::TOOLS, $given)))->toBe([])
        ->and(array_values(array_diff($given, DonorOsServer::TOOLS)))->toBe([]);
});

it('gives no area more than ten tools', function (AssistantArea $area): void {
    expect(count($area->tools()))->toBeLessThanOrEqual(10);
})->with(AssistantArea::cases());

it('can show a person what every tool that drafts would save', function (): void {
    foreach (DonorOsServer::TOOLS as $class) {
        $tool = app($class);

        expect($tool)->toBeInstanceOf(DonorOsTool::class)
            ->and($tool instanceof ProposesDraft)->toBe($tool->tier() === McpTier::Draft, "{$class} drafts, or shows a draft, and not both");
    }
});

it('gives a person only what their role allows', function (): void {
    $gifts = new AssistantScreen(AssistantArea::Gifts, 'Gifts');

    expect(toolsFor(UserRole::Finance, $gifts))->toContain('list_gifts', 'get_gift_detail', 'stage_draft_batch')
        ->and(toolsFor(UserRole::Viewer, $gifts))->not->toContain('list_gifts', 'get_gift_detail', 'stage_draft_batch');
});

it('offers another area only when it would give the person something new', function (): void {
    $user = User::factory()->create();
    $screen = new AssistantScreen(AssistantArea::People, 'Donor profile', 'constituent', 1);
    $toolbox = app(AssistantToolbox::class);

    $specs = collect($toolbox->specs($user, $screen, [AssistantArea::People]))->keyBy('name');
    $offered = data_get($specs[AssistantToolbox::OPEN_AREA]->schema, 'properties')->area['enum'];

    expect($offered)->toContain('gifts', 'reports')->not->toContain('people')
        ->and(collect($toolbox->specs($user, $screen, AssistantArea::cases()))->pluck('name'))->not->toContain(AssistantToolbox::OPEN_AREA);
});

it('tells a model that a draft is shown to the person first', function (): void {
    $specs = collect(app(AssistantToolbox::class)->specs(User::factory()->create(), new AssistantScreen(AssistantArea::People, 'People'), [AssistantArea::People]))->keyBy('name');

    expect($specs['log_donor_note']->description)->toContain('saved only if they agree')
        ->and($specs['get_donor_profile']->description)->not->toContain('saved only if they agree')
        ->and($specs['get_donor_profile']->schema['properties'])->toHaveProperty('donor_id');
});

it('brings an extension\'s tools to the pages it adds to, and to no other until they are asked for', function (): void {
    app(ExtensionRegistry::class)->register(new SampleExtension);
    config(['donoros.extensions.enabled' => ['sample']]);

    $gift = new AssistantScreen(AssistantArea::Gifts, 'Gift', 'gift', 1);
    $home = new AssistantScreen(AssistantArea::Overview, 'Home');

    expect(toolsFor(UserRole::Admin, $gift))->toContain('sample_count_seats')
        ->and(toolsFor(UserRole::Admin, $home))->not->toContain('sample_count_seats')
        ->and(toolsFor(UserRole::Admin, $home, [AssistantArea::Overview, AssistantArea::Extensions]))->toContain('sample_count_seats');
});
