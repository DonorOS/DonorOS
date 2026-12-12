<?php

declare(strict_types=1);

use App\Exceptions\InvariantViolationException;
use App\Models\Campaign;
use App\Models\Fund;
use App\Models\OrganizationSetting;
use App\Services\Organization\OrganizationSettingsService;
use App\Services\Payments\GatewayDesignationService;

it('uses the fund and campaign a payment names', function () {
    defaultFund('General Fund');
    $fund = Fund::factory()->create();
    $campaign = Campaign::factory()->create();

    $designation = app(GatewayDesignationService::class)->for($fund->id, $campaign->id);

    expect($designation->fund->is($fund))->toBeTrue()
        ->and($designation->campaign?->is($campaign))->toBeTrue()
        ->and($designation->notes)->toBe([]);
});

it('uses the default fund when a payment names none', function () {
    $default = defaultFund('General Fund');

    $designation = app(GatewayDesignationService::class)->for(null, null);

    expect($designation->fund->is($default))->toBeTrue()
        ->and($designation->campaign)->toBeNull()
        ->and($designation->notes)->toBe([]);
});

it('uses the default fund, with a note, when the named fund cannot be used', function (Closure $fundId) {
    $default = defaultFund('General Fund');
    $fundId = $fundId();

    $designation = app(GatewayDesignationService::class)->for($fundId, null);

    expect($designation->fund->is($default))->toBeTrue()
        ->and($designation->notes)->toBe(["The payment named fund {$fundId}, which is archived or unknown, so the default fund was used."]);
})->with([
    'an archived fund' => [fn (): int => Fund::factory()->archived()->create()->id],
    'a fund that does not exist' => [fn (): int => 999_999],
]);

it('sets no campaign, with a note, when the named campaign cannot be used', function (Closure $campaignId) {
    defaultFund('General Fund');
    $campaignId = $campaignId();

    $designation = app(GatewayDesignationService::class)->for(null, $campaignId);

    expect($designation->campaign)->toBeNull()
        ->and($designation->notes)->toBe(["The payment named campaign {$campaignId}, which is archived or unknown, so no campaign was set."]);
})->with([
    'an archived campaign' => [fn (): int => Campaign::factory()->archived()->create()->id],
    'a campaign that does not exist' => [fn (): int => 999_999],
]);

it('refuses a payment that names no usable fund when there is no default fund to fall back on', function (Closure $arrange) {
    $arrange();
    app(OrganizationSettingsService::class)->forget();

    expect(fn () => app(GatewayDesignationService::class)->for(null, null))
        ->toThrow(InvariantViolationException::class, 'Choose a default fund in Settings. A payment that names no fund is recorded to it.');
})->with([
    'no settings yet' => [fn () => null],
    'no default fund chosen' => [fn () => OrganizationSetting::factory()->create()],
    'a default fund that is archived' => [fn () => OrganizationSetting::factory()->create(['default_fund_id' => Fund::factory()->archived()->create()->id])],
]);
