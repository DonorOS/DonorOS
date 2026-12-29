<?php

declare(strict_types=1);

use App\Enums\AffiliationRole;
use App\Models\Affiliation;
use App\Models\Constituent;
use Illuminate\Support\Facades\Schema;

/*
 * The migration that lets a person return to a role, and gives an
 * organization one primary contact, is run here over rows that were on
 * file before it.
 */

it('leaves an organization the first of its current primary contacts, and loses no affiliation', function () {
    $migration = require database_path('migrations/2026_12_29_214500_keep_affiliations_and_add_connections.php');
    $migration->down();

    $organization = Constituent::factory()->organization()->create();
    $left = Affiliation::factory()->for($organization, 'organization')->create(['is_primary_contact' => true, 'ended_on' => '2025-05-31']);
    $first = Affiliation::factory()->for($organization, 'organization')->create(['is_primary_contact' => true]);
    $second = Affiliation::factory()->for($organization, 'organization')->create(['is_primary_contact' => true]);
    $elsewhere = Affiliation::factory()->create(['is_primary_contact' => true]);

    $migration->up();

    expect(Affiliation::query()->count())->toBe(4)
        ->and($left->refresh()->is_primary_contact)->toBeFalse()
        ->and($first->refresh()->is_primary_contact)->toBeTrue()
        ->and($second->refresh()->is_primary_contact)->toBeFalse()
        ->and($elsewhere->refresh()->is_primary_contact)->toBeTrue();
});

it('goes back to one affiliation of a role, and keeps the current one', function () {
    $person = Constituent::factory()->create();
    $organization = Constituent::factory()->organization()->create();
    $held = fn (AffiliationRole $role, ?string $endedOn): Affiliation => Affiliation::factory()
        ->for($person, 'constituent')
        ->for($organization, 'organization')
        ->create(['role' => $role, 'ended_on' => $endedOn, 'is_primary_contact' => false]);

    $current = $held(AffiliationRole::BoardMember, null);
    $held(AffiliationRole::BoardMember, '2024-12-31');
    $contact = $held(AffiliationRole::Contact, null);

    (require database_path('migrations/2026_12_29_214500_keep_affiliations_and_add_connections.php'))->down();

    expect(Affiliation::query()->orderBy('id')->pluck('id')->all())->toBe([$current->id, $contact->id])
        ->and($contact->refresh()->role)->toBe(AffiliationRole::Other)
        ->and(Schema::hasTable('constituent_connections'))->toBeFalse();
});
