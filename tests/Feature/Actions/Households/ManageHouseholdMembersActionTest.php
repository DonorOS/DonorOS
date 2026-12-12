<?php

declare(strict_types=1);

use App\Actions\Households\ManageHouseholdMembersAction;
use App\Enums\HouseholdRole;
use App\Exceptions\InvariantViolationException;
use App\Models\Constituent;
use App\Models\ExternalReference;
use App\Models\Interaction;
use App\Models\Receipt;
use App\Models\Tag;

it('moves an individual into a household and dissolves the one they left', function () {
    $elena = Constituent::factory()->create(['first_name' => 'Elena', 'last_name' => 'Morales']);
    $david = Constituent::factory()->create(['first_name' => 'David', 'last_name' => 'Morales']);
    $formerHousehold = $david->household;

    $david = app(ManageHouseholdMembersAction::class)->add($elena->household, $david, HouseholdRole::Spouse);

    expect($david->household_id)->toBe($elena->household_id)
        ->and($david->household_role)->toBe(HouseholdRole::Spouse);
    $this->assertModelMissing($formerHousehold);
    $this->assertDatabaseHas('households', [
        'id' => $elena->household_id,
        'name' => 'Morales Household',
        'formal_salutation' => 'Elena and David Morales',
        'informal_salutation' => 'Elena & David',
    ]);
});

it('promotes the spouse when the primary member moves out', function () {
    $elena = Constituent::factory()->create(['first_name' => 'Elena', 'last_name' => 'Morales']);
    $child = Constituent::factory()->inHousehold($elena->household, HouseholdRole::Child)->create(['first_name' => 'Mateo', 'last_name' => 'Morales']);
    $david = Constituent::factory()->inHousehold($elena->household, HouseholdRole::Spouse)->create(['first_name' => 'David', 'last_name' => 'Morales']);
    $ana = Constituent::factory()->create(['first_name' => 'Ana', 'last_name' => 'Chen']);

    app(ManageHouseholdMembersAction::class)->add($ana->household, $elena);

    expect($david->refresh()->household_role)->toBe(HouseholdRole::Primary)
        ->and($child->refresh()->household_role)->toBe(HouseholdRole::Child)
        ->and($elena->refresh()->household_role)->toBe(HouseholdRole::Other);
    $this->assertDatabaseHas('households', ['id' => $david->household_id, 'formal_salutation' => 'David Morales']);
    $this->assertDatabaseHas('households', ['id' => $ana->household_id, 'formal_salutation' => 'Ana Chen']);
});

it('refuses to add a second primary member', function () {
    $elena = Constituent::factory()->create();
    $david = Constituent::factory()->create();

    $add = fn () => app(ManageHouseholdMembersAction::class)->add($elena->household, $david, HouseholdRole::Primary);

    expect($add)->toThrow(InvariantViolationException::class, 'The household already has a primary member.');
    $this->assertDatabaseHas('constituents', ['id' => $david->id, 'household_id' => $david->household_id]);
});

it('refuses to put an organization in a household', function () {
    $elena = Constituent::factory()->create();
    $organization = Constituent::factory()->organization()->create();

    $add = fn () => app(ManageHouseholdMembersAction::class)->add($elena->household, $organization);

    expect($add)->toThrow(InvariantViolationException::class, 'Only an individual can belong to a household.');
});

it('moves a member out into a household of their own', function () {
    $elena = Constituent::factory()->create(['first_name' => 'Elena', 'last_name' => 'Morales']);
    $david = Constituent::factory()->inHousehold($elena->household, HouseholdRole::Spouse)->create(['first_name' => 'David', 'last_name' => 'Morales']);

    $household = app(ManageHouseholdMembersAction::class)->remove($david);

    expect($household->id)->not->toBe($elena->household_id)
        ->and($household->formal_salutation)->toBe('David Morales');
    $this->assertDatabaseHas('constituents', [
        'id' => $david->id,
        'household_id' => $household->id,
        'household_role' => HouseholdRole::Primary,
    ]);
    $this->assertDatabaseHas('households', ['id' => $elena->household_id, 'formal_salutation' => 'Elena Morales']);
});

it('leaves someone who is already on their own where they are', function () {
    $elena = Constituent::factory()->create();

    $household = app(ManageHouseholdMembersAction::class)->remove($elena);

    expect($household->id)->toBe($elena->household_id);
    $this->assertDatabaseCount('households', 1);
});

it('makes a member the primary member by swapping roles with the current one', function () {
    $elena = Constituent::factory()->create(['first_name' => 'Elena', 'last_name' => 'Morales']);
    $david = Constituent::factory()->inHousehold($elena->household, HouseholdRole::Spouse)->create(['first_name' => 'David', 'last_name' => 'Morales']);

    app(ManageHouseholdMembersAction::class)->changeRole($david, HouseholdRole::Primary);

    expect($david->refresh()->household_role)->toBe(HouseholdRole::Primary)
        ->and($elena->refresh()->household_role)->toBe(HouseholdRole::Spouse);
    $this->assertDatabaseHas('households', ['id' => $elena->household_id, 'formal_salutation' => 'David and Elena Morales']);
});

it('changes the role of a member who is not the primary member', function () {
    $elena = Constituent::factory()->create();
    $relative = Constituent::factory()->inHousehold($elena->household, HouseholdRole::Other)->create();

    app(ManageHouseholdMembersAction::class)->changeRole($relative, HouseholdRole::Child);

    $this->assertDatabaseHas('constituents', ['id' => $relative->id, 'household_role' => HouseholdRole::Child]);
    $this->assertDatabaseHas('constituents', ['id' => $elena->id, 'household_role' => HouseholdRole::Primary]);
});

it('refuses to leave a household without a primary member', function () {
    $elena = Constituent::factory()->create();
    Constituent::factory()->inHousehold($elena->household, HouseholdRole::Spouse)->create();

    $demote = fn () => app(ManageHouseholdMembersAction::class)->changeRole($elena, HouseholdRole::Other);

    expect($demote)->toThrow(InvariantViolationException::class, 'A household needs a primary member.');
});

it('hands a dissolved household\'s notes to the member who left it', function () {
    $elena = Constituent::factory()->create();
    $david = Constituent::factory()->create();
    $note = Interaction::factory()->aboutHousehold($david->household)->create();
    $david->household->tags()->attach(Tag::factory()->create());
    ExternalReference::factory()->create(['referenceable_type' => 'household', 'referenceable_id' => $david->household_id]);

    app(ManageHouseholdMembersAction::class)->add($elena->household, $david, HouseholdRole::Spouse);

    $this->assertDatabaseHas('interactions', ['id' => $note->id, 'household_id' => null, 'constituent_id' => $david->id]);
    $this->assertDatabaseCount('households', 1);
    $this->assertDatabaseCount('taggables', 0);
    $this->assertDatabaseCount('external_references', 0);
});

it('keeps an emptied household that receipts were issued to', function () {
    $elena = Constituent::factory()->create();
    $david = Constituent::factory()->create();
    $formerHousehold = $david->household;
    $receipt = Receipt::factory()->forHousehold($formerHousehold)->create();

    app(ManageHouseholdMembersAction::class)->add($elena->household, $david, HouseholdRole::Spouse);

    $this->assertModelExists($formerHousehold);
    $this->assertDatabaseHas('receipts', ['id' => $receipt->id, 'household_id' => $formerHousehold->id]);
});
