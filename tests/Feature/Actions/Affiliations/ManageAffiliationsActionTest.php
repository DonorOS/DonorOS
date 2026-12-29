<?php

declare(strict_types=1);

use App\Actions\Affiliations\Data\AffiliationData;
use App\Actions\Affiliations\ManageAffiliationsAction;
use App\Enums\AffiliationRole;
use App\Exceptions\InvariantViolationException;
use App\Models\Affiliation;
use App\Models\Constituent;
use Carbon\CarbonImmutable;

/*
 * A person's roles at organizations: current until they end, kept as
 * history once they have, and one primary contact for an organization.
 */

beforeEach(function () {
    $this->travelTo('2026-12-12 10:00:00');
    $this->affiliations = app(ManageAffiliationsAction::class);
    $this->person = Constituent::factory()->create(['first_name' => 'Ada', 'last_name' => 'Vale', 'display_name' => 'Ada Vale']);
    $this->organization = Constituent::factory()->organization()->create(['organization_name' => 'Northside Bakery', 'display_name' => 'Northside Bakery']);
});

it('adds a role with its title and dates', function () {
    $affiliation = $this->affiliations->add($this->person, $this->organization, new AffiliationData(
        role: AffiliationRole::Employee,
        title: '  Head baker ',
        startedOn: CarbonImmutable::parse('2020-03-01'),
        isPrimaryContact: true,
    ));

    $this->assertDatabaseHas('affiliations', [
        'id' => $affiliation->id,
        'constituent_id' => $this->person->id,
        'organization_id' => $this->organization->id,
        'role' => 'employee',
        'title' => 'Head baker',
        'started_on' => '2020-03-01',
        'ended_on' => null,
        'is_primary_contact' => true,
    ]);
});

it('keeps an ended role as history, and lets the person return to it', function () {
    $first = $this->affiliations->add($this->person, $this->organization, new AffiliationData(AffiliationRole::BoardMember, startedOn: CarbonImmutable::parse('2018-01-01'), isPrimaryContact: true));
    $this->affiliations->update($first, new AffiliationData(AffiliationRole::BoardMember, startedOn: CarbonImmutable::parse('2018-01-01'), endedOn: CarbonImmutable::parse('2022-12-31')));
    $second = $this->affiliations->add($this->person, $this->organization, new AffiliationData(AffiliationRole::BoardMember, startedOn: CarbonImmutable::parse('2025-01-01')));

    expect($first->refresh()->isCurrent())->toBeFalse()
        ->and($first->is_primary_contact)->toBeFalse()
        ->and(Affiliation::query()->current()->pluck('id')->all())->toBe([$second->id])
        ->and(Affiliation::query()->count())->toBe(2);
});

it('gives an organization one primary contact, and replaces the one it had', function () {
    $elsewhere = Affiliation::factory()->create(['constituent_id' => $this->person->id, 'is_primary_contact' => true]);
    $first = $this->affiliations->add($this->person, $this->organization, new AffiliationData(AffiliationRole::Owner, isPrimaryContact: true));
    $second = $this->affiliations->add(Constituent::factory()->create(), $this->organization, new AffiliationData(AffiliationRole::Contact, isPrimaryContact: true));

    expect([$first->refresh()->is_primary_contact, $second->refresh()->is_primary_contact, $elsewhere->refresh()->is_primary_contact])->toBe([false, true, true]);
});

it('refuses what an affiliation cannot say', function (Closure $attempt, string $reason) {
    expect(fn () => $attempt($this->affiliations, $this->person, $this->organization))->toThrow(InvariantViolationException::class, $reason);
    $this->assertDatabaseCount('affiliations', 0);
})->with([
    'an organization at an organization' => [
        fn ($affiliations, $person, $organization) => $affiliations->add(Constituent::factory()->organization()->create(), $organization, new AffiliationData(AffiliationRole::Other)),
        'A role joins a person to an organization.',
    ],
    'a person at a person' => [
        fn ($affiliations, $person) => $affiliations->add($person, Constituent::factory()->create(), new AffiliationData(AffiliationRole::Other)),
        'A role joins a person to an organization.',
    ],
    'an end before the start' => [
        fn ($affiliations, $person, $organization) => $affiliations->add($person, $organization, new AffiliationData(AffiliationRole::Other, startedOn: CarbonImmutable::parse('2026-02-01'), endedOn: CarbonImmutable::parse('2026-01-31'))),
        'A role cannot end before it starts.',
    ],
    'an end that is still to come' => [
        fn ($affiliations, $person, $organization) => $affiliations->add($person, $organization, new AffiliationData(AffiliationRole::Other, endedOn: CarbonImmutable::parse('2026-12-13'))),
        'An end date is the last day of a role, so it cannot be in the future.',
    ],
    'a primary contact whose role has ended' => [
        fn ($affiliations, $person, $organization) => $affiliations->add($person, $organization, new AffiliationData(AffiliationRole::Other, endedOn: CarbonImmutable::parse('2026-12-12'), isPrimaryContact: true)),
        'Someone whose role has ended cannot be the primary contact of Northside Bakery.',
    ],
    'a primary contact who has died' => [
        fn ($affiliations, $person, $organization) => $affiliations->add(tap($person)->update(['is_deceased' => true]), $organization, new AffiliationData(AffiliationRole::Other, isPrimaryContact: true)),
        'Ada Vale has died, so they cannot be the primary contact of Northside Bakery.',
    ],
    'a title that is too long' => [
        fn ($affiliations, $person, $organization) => $affiliations->add($person, $organization, new AffiliationData(AffiliationRole::Other, title: str_repeat('a', 256))),
        'The title is longer than 255 characters.',
    ],
]);

it('refuses the same current role twice, whether it is added or changed to', function () {
    $this->affiliations->add($this->person, $this->organization, new AffiliationData(AffiliationRole::Employee));
    $board = $this->affiliations->add($this->person, $this->organization, new AffiliationData(AffiliationRole::BoardMember));
    $reason = 'Ada Vale already has the role Employee at Northside Bakery.';

    expect(fn () => $this->affiliations->add($this->person, $this->organization, new AffiliationData(AffiliationRole::Employee)))->toThrow(InvariantViolationException::class, $reason)
        ->and(fn () => $this->affiliations->update($board, new AffiliationData(AffiliationRole::Employee)))->toThrow(InvariantViolationException::class, $reason)
        // What is saved as it was is not a second one.
        ->and($this->affiliations->update($board, new AffiliationData(AffiliationRole::BoardMember, title: 'Chair'))->title)->toBe('Chair');
});

it('removes a role, and leaves both records', function () {
    $affiliation = $this->affiliations->add($this->person, $this->organization, new AffiliationData(AffiliationRole::Employee));

    $this->affiliations->remove($affiliation);

    $this->assertDatabaseCount('affiliations', 0);
    $this->assertDatabaseCount('constituents', 2);
});
