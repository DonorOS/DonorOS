<?php

declare(strict_types=1);

use App\Actions\Campaigns\Data\CampaignData;
use App\Actions\Campaigns\ManageCampaignsAction;
use App\Exceptions\InvariantViolationException;
use App\Models\Campaign;
use App\Models\OrganizationSetting;
use App\Services\Organization\OrganizationSettingsService;

/*
 * Campaigns are written through one action, by the workspace and by an
 * import alike.
 */

it('creates a campaign in the organization\'s currency, tidying what was typed', function () {
    OrganizationSetting::factory()->create(['currency' => 'CAD']);
    app(OrganizationSettingsService::class)->forget();

    $campaign = app(ManageCampaignsAction::class)->create(new CampaignData(
        name: '  Capital   Campaign ',
        code: ' CAP26 ',
        startsOn: '2026-01-01 00:00:00',
        endsOn: '2026-12-31',
        goalCents: 25_000_000,
        description: " A new roof.\n",
    ));

    expect($campaign->refresh()->only(['parent_id', 'name', 'code', 'goal_cents', 'currency', 'description']))->toBe([
        'parent_id' => null,
        'name' => 'Capital Campaign',
        'code' => 'CAP26',
        'goal_cents' => 25_000_000,
        'currency' => 'CAD',
        'description' => 'A new roof.',
    ])
        ->and($campaign->starts_on?->toDateString())->toBe('2026-01-01')
        ->and($campaign->ends_on?->toDateString())->toBe('2026-12-31');
});

it('makes a campaign part of another', function () {
    $annual = Campaign::factory()->create(['name' => 'Annual Fund 2026']);

    $appeal = app(ManageCampaignsAction::class)->create(new CampaignData(name: 'Spring Appeal', parent: $annual));

    expect($appeal->refresh()->parent?->is($annual))->toBeTrue()
        ->and($appeal->only(['code', 'goal_cents', 'description']))->toBe(['code' => null, 'goal_cents' => null, 'description' => null]);
});

it('refuses a campaign a rule does not allow', function (CampaignData $data, string $reason) {
    Campaign::factory()->create(['name' => 'Annual Fund 2026', 'code' => 'AF26']);

    expect(fn () => app(ManageCampaignsAction::class)->create($data))->toThrow(InvariantViolationException::class, $reason)
        ->and(Campaign::query()->count())->toBe(1);
})->with([
    'no name' => [fn () => new CampaignData(name: ' '), 'Give the campaign a name.'],
    'a name that is too long' => [fn () => new CampaignData(name: str_repeat('a', 256)), 'at most 255 characters'],
    'a code that is too long' => [fn () => new CampaignData(name: 'Gala', code: str_repeat('G', 33)), 'at most 32 characters'],
    'a code in use in another case' => [fn () => new CampaignData(name: 'Gala', code: 'af26'), 'Another campaign already has the code af26.'],
    'an end before its start' => [fn () => new CampaignData(name: 'Gala', startsOn: '2026-06-02', endsOn: '2026-06-01'), 'A campaign cannot end before it starts.'],
    'a date that is not one' => [fn () => new CampaignData(name: 'Gala', startsOn: 'the first of never'), 'The start date is not a date DonorOS can read.'],
    'a goal of nothing' => [fn () => new CampaignData(name: 'Gala', goalCents: 0), 'A goal is more than zero.'],
    'a goal below nothing' => [fn () => new CampaignData(name: 'Gala', goalCents: -500), 'A goal is more than zero.'],
]);

it('lets two campaigns share a name', function () {
    Campaign::factory()->create(['name' => 'Spring Appeal']);

    app(ManageCampaignsAction::class)->create(new CampaignData(name: 'Spring Appeal'));

    expect(Campaign::query()->where('name', 'Spring Appeal')->count())->toBe(2);
});

it('changes a campaign, and leaves its currency as it is', function () {
    $campaign = Campaign::factory()->create(['name' => 'Gala', 'code' => 'GALA', 'goal_cents' => 50_000, 'currency' => 'EUR', 'starts_on' => '2026-05-01']);

    app(ManageCampaignsAction::class)->update($campaign, new CampaignData(name: 'Spring Gala', code: 'gala', goalCents: 75_000));

    expect($campaign->refresh()->only(['name', 'code', 'goal_cents', 'currency', 'starts_on']))->toBe([
        'name' => 'Spring Gala',
        'code' => 'gala',
        'goal_cents' => 75_000,
        'currency' => 'EUR',
        'starts_on' => null,
    ]);
});

it('never makes a campaign part of itself, directly or through the campaigns between', function () {
    $annual = Campaign::factory()->create(['name' => 'Annual Fund']);
    $spring = Campaign::factory()->childOf($annual)->create(['name' => 'Spring Appeal']);
    $mailing = Campaign::factory()->childOf($spring)->create(['name' => 'Spring Mailing']);
    $campaigns = app(ManageCampaignsAction::class);

    expect(fn () => $campaigns->update($annual, new CampaignData(name: 'Annual Fund', parent: $annual)))
        ->toThrow(InvariantViolationException::class, 'A campaign cannot be part of itself.')
        ->and(fn () => $campaigns->update($annual, new CampaignData(name: 'Annual Fund', parent: $mailing)))
        ->toThrow(InvariantViolationException::class, 'Spring Mailing is part of Annual Fund, so Annual Fund cannot be part of it.')
        ->and($annual->refresh()->parent_id)->toBeNull();

    $campaigns->update($mailing, new CampaignData(name: 'Spring Mailing', parent: $annual));

    expect($mailing->refresh()->parent_id)->toBe($annual->id);
});
