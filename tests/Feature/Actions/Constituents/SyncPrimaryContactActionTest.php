<?php

declare(strict_types=1);

use App\Actions\Constituents\SyncPrimaryContactAction;
use App\Exceptions\InvariantViolationException;
use App\Models\Constituent;
use App\Models\EmailAddress;
use App\Models\PhoneNumber;

it('adds a first email address and phone number as the primary ones', function () {
    $person = Constituent::factory()->create();

    $synced = app(SyncPrimaryContactAction::class)->handle($person, ' Ada@Example.org ', '+15035550100');

    expect($synced->primaryEmail?->email)->toBe('ada@example.org')
        ->and($synced->primaryPhone?->number)->toBe('+15035550100');
});

it('keeps the address that was primary, no longer as the primary one', function () {
    $person = Constituent::factory()->create();
    EmailAddress::factory()->create(['constituent_id' => $person->id, 'email' => 'old@example.org', 'is_primary' => true]);
    PhoneNumber::factory()->create(['constituent_id' => $person->id, 'number' => '+15035550100', 'is_primary' => true]);

    app(SyncPrimaryContactAction::class)->handle($person, 'new@example.org', '+15035550199');

    expect($person->emailAddresses()->orderBy('id')->get()->map->only(['email', 'is_primary'])->all())->toBe([
        ['email' => 'old@example.org', 'is_primary' => false],
        ['email' => 'new@example.org', 'is_primary' => true],
    ])->and($person->phoneNumbers()->orderBy('id')->get()->map->only(['number', 'is_primary'])->all())->toBe([
        ['number' => '+15035550100', 'is_primary' => false],
        ['number' => '+15035550199', 'is_primary' => true],
    ]);
});

it('promotes an address the constituent already has', function () {
    $person = Constituent::factory()->create();
    EmailAddress::factory()->create(['constituent_id' => $person->id, 'email' => 'home@example.org', 'is_primary' => true]);
    EmailAddress::factory()->create(['constituent_id' => $person->id, 'email' => 'work@example.org', 'is_primary' => false]);

    app(SyncPrimaryContactAction::class)->handle($person, 'work@example.org');

    expect($person->emailAddresses()->count())->toBe(2)
        ->and($person->primaryEmail()->sole()->email)->toBe('work@example.org');
});

it('changes nothing when a value is blank', function () {
    $person = Constituent::factory()->create();
    EmailAddress::factory()->create(['constituent_id' => $person->id, 'email' => 'home@example.org', 'is_primary' => true]);

    app(SyncPrimaryContactAction::class)->handle($person, '', null);

    expect($person->primaryEmail()->sole()->email)->toBe('home@example.org')
        ->and($person->phoneNumbers()->count())->toBe(0);
});

it('refuses an email address that is not one', function () {
    $person = Constituent::factory()->create();

    expect(fn () => app(SyncPrimaryContactAction::class)->handle($person, 'not-an-address'))
        ->toThrow(InvariantViolationException::class, 'Enter a valid email address.');

    expect($person->emailAddresses()->count())->toBe(0);
});
