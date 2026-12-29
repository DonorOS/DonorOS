<?php

declare(strict_types=1);

use App\Actions\Gifts\Data\DesignationData;
use App\Actions\Gifts\Data\SoftCreditData;
use App\Enums\PledgeStatus;
use App\Enums\ProfileScope;
use App\Enums\SoftCreditType;
use App\Models\Address;
use App\Models\Affiliation;
use App\Models\Constituent;
use App\Models\ConstituentConnection;
use App\Models\Fund;
use App\Models\Pledge;
use App\Models\RecurringPlan;
use App\Services\Profiles\ConstituentProfileService;
use App\Services\Profiles\Data\PledgeProgress;

beforeEach(function () {
    $this->travelTo('2026-12-12 10:00:00');
});

it('offers the household view only when the household has two or more members', function () {
    [$primary, $spouse] = couple();
    $solo = Constituent::factory()->create();
    $organization = Constituent::factory()->organization()->create();
    $service = app(ConstituentProfileService::class);

    expect($service->for($primary)->hasHouseholdView)->toBeTrue()
        ->and($service->for($spouse)->hasHouseholdView)->toBeTrue()
        ->and($service->for($solo)->hasHouseholdView)->toBeFalse()
        ->and($service->for($organization)->hasHouseholdView)->toBeFalse()
        ->and($service->for($organization)->members)->toBeEmpty();
});

it('falls back to the individual view when there is no household to show', function () {
    $solo = Constituent::factory()->create();
    $organization = Constituent::factory()->organization()->create();
    $service = app(ConstituentProfileService::class);

    expect($service->for($solo, ProfileScope::Household)->scope)->toBe(ProfileScope::Individual)
        ->and($service->for($organization, ProfileScope::Household)->scope)->toBe(ProfileScope::Individual);
});

it('totals one person\'s giving, with soft credit and deductible amounts kept apart', function () {
    $person = Constituent::factory()->create();
    $employer = Constituent::factory()->organization()->create();

    recordGift($person, 10_000, giftDate: '2025-05-01');
    recordGift($person, 20_000, giftDate: '2026-05-01', fairMarketValueCents: 5_000);
    recordGift($employer, 7_500, giftDate: '2026-06-01', softCredits: [new SoftCreditData($person, SoftCreditType::EmployerMatch)]);

    $profile = app(ConstituentProfileService::class)->for($person);

    expect($profile->lifetime->hardCreditCents)->toBe(30_000)
        ->and($profile->lifetime->taxDeductibleCents)->toBe(25_000)
        ->and($profile->lifetime->softCreditCents)->toBe(7_500)
        ->and($profile->lifetime->giftCount)->toBe(2)
        ->and($profile->yearToDate->hardCreditCents)->toBe(20_000)
        ->and($profile->yearLabel)->toBe('2026');
});

it('rolls up a household without counting a gift twice', function () {
    [$primary, $spouse] = couple();
    $foundation = Constituent::factory()->organization()->create();

    recordGift($primary, 10_000, softCredits: [new SoftCreditData($spouse, SoftCreditType::HouseholdMember)]);
    recordGift($spouse, 2_500);
    recordGift($foundation, 40_000, softCredits: [
        new SoftCreditData($primary, SoftCreditType::DafAdvisor),
        new SoftCreditData($spouse, SoftCreditType::DafAdvisor),
    ]);

    $service = app(ConstituentProfileService::class);
    $household = $service->for($primary, ProfileScope::Household);

    expect($household->scope)->toBe(ProfileScope::Household)
        ->and($household->lifetime->hardCreditCents)->toBe(12_500)
        ->and($household->lifetime->softCreditCents)->toBe(40_000)
        ->and($household->lifetime->giftCount)->toBe(2)
        ->and($service->for($primary)->lifetime->hardCreditCents)->toBe(10_000)
        ->and($service->for($spouse)->lifetime->softCreditCents)->toBe(50_000);
});

it('shows zero giving for someone who has not given', function () {
    $profile = app(ConstituentProfileService::class)->for(Constituent::factory()->create());

    expect([$profile->lifetime->hardCreditCents, $profile->lifetime->giftCount, $profile->lifetime->lastGiftOn])->toBe([0, 0, null]);
});

it('lists plans that are not canceled and pledges still being paid, with their progress', function () {
    [$primary, $spouse] = couple();
    $fund = Fund::factory()->create();

    $plan = RecurringPlan::factory()->pastDue()->create(['constituent_id' => $primary->id]);
    RecurringPlan::factory()->canceled()->create(['constituent_id' => $primary->id]);
    $spousePlan = RecurringPlan::factory()->create(['constituent_id' => $spouse->id]);

    $pledge = Pledge::factory()->create(['constituent_id' => $primary->id, 'total_cents' => 120_000]);
    Pledge::factory()->status(PledgeStatus::Fulfilled)->create(['constituent_id' => $primary->id]);
    recordGift($primary, 30_000, pledge: $pledge, designations: [new DesignationData($fund)]);

    $service = app(ConstituentProfileService::class);
    $individual = $service->for($primary);
    $progress = $individual->pledges->sole();

    expect($individual->recurringPlans->pluck('id')->all())->toBe([$plan->id])
        ->and($service->for($primary, ProfileScope::Household)->recurringPlans->pluck('id')->all())->toBe([$plan->id, $spousePlan->id])
        ->and($progress)->toBeInstanceOf(PledgeProgress::class)
        ->and([$progress->balance->pledgedCents, $progress->balance->receivedCents, $progress->balance->remainingCents, $progress->percent])
        ->toBe([120_000, 30_000, 90_000, 25]);
});

it('lists the household\'s members with the primary member first, and a person\'s organizations', function () {
    [$primary, $spouse] = couple();
    $employer = Constituent::factory()->organization()->create();
    Affiliation::factory()->create(['constituent_id' => $spouse->id, 'organization_id' => $employer->id]);

    $service = app(ConstituentProfileService::class);

    expect($service->for($spouse)->members->pluck('id')->all())->toBe([$primary->id, $spouse->id])
        ->and($service->for($spouse)->affiliations->sole()->organization_id)->toBe($employer->id)
        ->and($service->for($employer)->affiliations->sole()->constituent_id)->toBe($spouse->id);
});

it('lists no more affiliations and connections than were asked for, with how many there are', function () {
    $organization = Constituent::factory()->organization()->create();
    Affiliation::factory()->count(10)->create(['organization_id' => $organization->id]);
    $person = Constituent::factory()->create();
    ConstituentConnection::factory()->count(5)->create(['from_constituent_id' => $person->id]);
    ConstituentConnection::factory()->count(5)->create(['to_constituent_id' => $person->id]);

    $service = app(ConstituentProfileService::class);
    $people = $service->for($organization);
    $connected = $service->for($person, connectionLimit: 9);

    expect([$people->affiliations->count(), $people->affiliationCount, $people->connections->count(), $people->connectionCount])->toBe([8, 10, 0, 0])
        ->and([$connected->connections->count(), $connected->connectionCount])->toBe([9, 10])
        ->and($service->for($organization, affiliationLimit: 33)->affiliations)->toHaveCount(10);
});

it('lists a person\'s own addresses before the household\'s, and the household\'s alone in its view', function () {
    [$primary, $spouse] = couple();
    $cabin = Address::factory()->create(['household_id' => $primary->household_id]);
    $home = Address::factory()->primary()->create(['household_id' => $primary->household_id]);
    $office = Address::factory()->ownedBy($primary)->primary()->create();
    Address::factory()->primary()->create();

    $service = app(ConstituentProfileService::class);

    expect($service->for($primary)->addresses->pluck('id')->all())->toBe([$office->id, $home->id, $cabin->id])
        ->and($service->for($primary, ProfileScope::Household)->addresses->pluck('id')->all())->toBe([$home->id, $cabin->id])
        ->and($service->for($spouse)->addresses->pluck('id')->all())->toBe([$home->id, $cabin->id]);
});

it('lists an organization\'s own addresses', function () {
    $employer = Constituent::factory()->organization()->create();
    $office = Address::factory()->ownedBy($employer)->primary()->create();

    expect(app(ConstituentProfileService::class)->for($employer)->addresses->pluck('id')->all())->toBe([$office->id]);
});
