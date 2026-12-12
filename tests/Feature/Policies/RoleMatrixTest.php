<?php

declare(strict_types=1);

use App\Enums\Ability;
use App\Enums\UserRole;
use App\Models\Campaign;
use App\Models\Constituent;
use App\Models\Fund;
use App\Models\Gift;
use App\Models\GiftBatch;
use App\Models\Household;
use App\Models\Receipt;
use App\Models\ReceiptRun;
use App\Models\User;

/*
 * What each role may do. A role's abilities are the gates, and the policies
 * answer from them.
 */

it('gives each role its abilities and no others', function (UserRole $role, array $abilities) {
    $user = User::factory()->role($role)->create();

    foreach (Ability::cases() as $ability) {
        expect($user->can($ability->value))->toBe(in_array($ability, $abilities, true), $ability->value);
    }
})->with([
    'admin' => [UserRole::Admin, Ability::cases()],
    'development staff' => [UserRole::Development, [
        Ability::ViewConstituents, Ability::ManageConstituents, Ability::ManageGifts,
        Ability::ViewCampaignsAndFunds, Ability::ManageCampaignsAndFunds, Ability::ViewReports,
    ]],
    'finance' => [UserRole::Finance, [
        Ability::ViewConstituents, Ability::ManageGifts, Ability::ViewCampaignsAndFunds, Ability::ViewReports,
    ]],
    'viewer' => [UserRole::Viewer, [Ability::ViewCampaignsAndFunds, Ability::ViewReports]],
]);

it('answers each policy from the role', function (string $model, string $method, array $allowed) {
    foreach (UserRole::cases() as $role) {
        $user = User::factory()->role($role)->create();

        expect($user->can($method, new $model))->toBe(in_array($role, $allowed, true), $role->value);
    }
})->with([
    'see people' => [Constituent::class, 'viewAny', [UserRole::Admin, UserRole::Development, UserRole::Finance]],
    'open a profile' => [Constituent::class, 'view', [UserRole::Admin, UserRole::Development, UserRole::Finance]],
    'add a person' => [Constituent::class, 'create', [UserRole::Admin, UserRole::Development]],
    'edit a person' => [Constituent::class, 'update', [UserRole::Admin, UserRole::Development]],
    'delete a person' => [Constituent::class, 'delete', []],
    'see households' => [Household::class, 'viewAny', [UserRole::Admin, UserRole::Development, UserRole::Finance]],
    'edit a household' => [Household::class, 'update', [UserRole::Admin, UserRole::Development]],
    'see gifts' => [Gift::class, 'viewAny', [UserRole::Admin, UserRole::Development, UserRole::Finance]],
    'open a gift' => [Gift::class, 'view', [UserRole::Admin, UserRole::Development, UserRole::Finance]],
    'record a gift' => [Gift::class, 'create', [UserRole::Admin, UserRole::Development, UserRole::Finance]],
    'see batches' => [GiftBatch::class, 'viewAny', [UserRole::Admin, UserRole::Development, UserRole::Finance]],
    'open a batch' => [GiftBatch::class, 'create', [UserRole::Admin, UserRole::Development, UserRole::Finance]],
    'work in a batch' => [GiftBatch::class, 'update', [UserRole::Admin, UserRole::Development, UserRole::Finance]],
    'see receipts' => [Receipt::class, 'viewAny', [UserRole::Admin, UserRole::Development, UserRole::Finance]],
    'issue a receipt' => [Receipt::class, 'create', [UserRole::Admin, UserRole::Development, UserRole::Finance]],
    'start a receipt run' => [ReceiptRun::class, 'create', [UserRole::Admin, UserRole::Development, UserRole::Finance]],
    'see campaigns' => [Campaign::class, 'viewAny', UserRole::cases()],
    'add a campaign' => [Campaign::class, 'create', [UserRole::Admin, UserRole::Development]],
    'edit a campaign' => [Campaign::class, 'update', [UserRole::Admin, UserRole::Development]],
    'delete a campaign' => [Campaign::class, 'delete', []],
    'see funds' => [Fund::class, 'viewAny', UserRole::cases()],
    'add a fund' => [Fund::class, 'create', [UserRole::Admin, UserRole::Development]],
    'edit a fund' => [Fund::class, 'update', [UserRole::Admin, UserRole::Development]],
    'delete a fund' => [Fund::class, 'delete', []],
    'see the team' => [User::class, 'viewAny', [UserRole::Admin]],
    'invite someone' => [User::class, 'create', [UserRole::Admin]],
    'change someone\'s access' => [User::class, 'update', [UserRole::Admin]],
    'delete an account' => [User::class, 'delete', []],
]);

it('allows a deactivated user nothing, whatever their role', function () {
    $user = User::factory()->deactivated()->create();

    foreach (Ability::cases() as $ability) {
        expect($user->can($ability->value))->toBeFalse($ability->value);
    }

    expect($user->can('viewAny', Constituent::class))->toBeFalse()
        ->and($user->canAccessPanel(filament()->getDefaultPanel()))->toBeFalse();
});

it('makes a new account a viewer until it is given a role', function () {
    $user = User::create(['name' => 'Grace Hopper', 'email' => 'grace@example.org', 'password' => 'a-long-password']);

    expect($user->refresh()->role)->toBe(UserRole::Viewer);
});

it('does not take a role from a form', function () {
    $user = new User(['name' => 'Grace Hopper', 'email' => 'grace@example.org', 'password' => 'a-long-password', 'role' => 'admin']);

    expect($user->role)->toBe(UserRole::Viewer);
});
