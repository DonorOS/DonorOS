<?php

declare(strict_types=1);

use App\Actions\Connections\ManageConnectionsAction;
use App\Enums\ConnectionRole;
use App\Enums\ConnectionType;
use App\Exceptions\InvariantViolationException;
use App\Models\Constituent;
use App\Models\ConstituentConnection;
use App\Services\Giving\GivingSummaryService;

/*
 * The connections between two people: stored once, and read from both
 * sides.
 */

beforeEach(function () {
    $this->connections = app(ManageConnectionsAction::class);
    $this->ada = Constituent::factory()->create(['first_name' => 'Ada', 'last_name' => 'Vale', 'display_name' => 'Ada Vale']);
    $this->ben = Constituent::factory()->create(['first_name' => 'Ben', 'last_name' => 'Hart', 'display_name' => 'Ben Hart']);
});

it('reads a connection from both sides', function (ConnectionRole $role, ConnectionType $type, ConnectionRole $fromTheOther) {
    $connection = $this->connections->add($this->ada, $this->ben, $role, ' A few words ');

    expect($connection->type)->toBe($type)
        ->and($connection->description)->toBe('A few words')
        ->and($connection->roleFor($this->ada))->toBe($role)
        ->and($connection->other($this->ada)->id)->toBe($this->ben->id)
        ->and($connection->roleFor($this->ben))->toBe($fromTheOther)
        ->and($connection->other($this->ben)->id)->toBe($this->ada->id);
})->with([
    'a parent' => [ConnectionRole::Parent, ConnectionType::ParentChild, ConnectionRole::Child],
    'a child' => [ConnectionRole::Child, ConnectionType::ParentChild, ConnectionRole::Parent],
    'a sibling' => [ConnectionRole::Sibling, ConnectionType::Sibling, ConnectionRole::Sibling],
    'other family' => [ConnectionRole::Family, ConnectionType::Family, ConnectionRole::Family],
    'a friend' => [ConnectionRole::Friend, ConnectionType::Friend, ConnectionRole::Friend],
    'who introduced them' => [ConnectionRole::Introducer, ConnectionType::Introduction, ConnectionRole::Introduced],
    'whom they introduced' => [ConnectionRole::Introduced, ConnectionType::Introduction, ConnectionRole::Introducer],
]);

it('keeps one connection of a type between two people, whichever it is entered for', function () {
    $this->connections->add($this->ada, $this->ben, ConnectionRole::Parent);
    $friends = $this->connections->add($this->ada, $this->ben, ConnectionRole::Friend);
    $reason = 'are already connected in this way.';

    expect(fn () => $this->connections->add($this->ben, $this->ada, ConnectionRole::Parent))->toThrow(InvariantViolationException::class, $reason)
        ->and(fn () => $this->connections->add($this->ben, $this->ada, ConnectionRole::Friend))->toThrow(InvariantViolationException::class, $reason)
        ->and(fn () => $this->connections->update($friends, $this->ben, ConnectionRole::Child))->toThrow(InvariantViolationException::class, $reason)
        ->and(ConstituentConnection::query()->count())->toBe(2);
});

it('changes what a connection says, seen from either side', function () {
    $connection = $this->connections->add($this->ada, $this->ben, ConnectionRole::Friend, 'From college');

    $connection = $this->connections->update($connection, $this->ben, ConnectionRole::Parent);

    expect($connection->roleFor($this->ada))->toBe(ConnectionRole::Child)
        ->and($connection->from_constituent_id)->toBe($this->ada->id)
        ->and($connection->description)->toBeNull()
        ->and(fn () => $this->connections->update($connection, Constituent::factory()->create(), ConnectionRole::Friend))->toThrow(InvariantViolationException::class, 'This connection is between two other people.');
});

it('refuses a person and themselves, an organization, and words that are too long', function () {
    $organization = Constituent::factory()->organization()->create();

    expect(fn () => $this->connections->add($this->ada, $this->ada, ConnectionRole::Friend))->toThrow(InvariantViolationException::class, 'A connection is between two different people.')
        ->and(fn () => $this->connections->add($this->ada, $organization, ConnectionRole::Friend))->toThrow(InvariantViolationException::class, 'A connection is between two people.')
        ->and(fn () => $this->connections->add($this->ada, $this->ben, ConnectionRole::Friend, str_repeat('a', 256)))->toThrow(InvariantViolationException::class, 'The description is longer than 255 characters.');
    $this->assertDatabaseCount('constituent_connections', 0);
});

it('adds nothing to what either person is credited with', function () {
    recordGift($this->ada, 25_000);
    $this->connections->add($this->ada, $this->ben, ConnectionRole::Child);

    $given = app(GivingSummaryService::class)->forConstituent($this->ben)->get('USD');

    expect([$given?->hardCreditCents ?? 0, $given?->softCreditCents ?? 0])->toBe([0, 0]);
    $this->assertDatabaseCount('soft_credits', 0);
});

it('removes a connection, and leaves both people', function () {
    $this->connections->remove($this->connections->add($this->ada, $this->ben, ConnectionRole::Friend));

    $this->assertDatabaseCount('constituent_connections', 0);
    $this->assertDatabaseCount('constituents', 2);
});
