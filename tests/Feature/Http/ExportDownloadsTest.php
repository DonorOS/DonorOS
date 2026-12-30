<?php

declare(strict_types=1);

use App\Enums\UserRole;
use App\Models\Constituent;
use App\Models\User;

/*
 * A pinned view and a Data Health check export as a download of their own,
 * written as the rows are read. The pages' own tests cover what a file
 * holds. These cover the address: who may ask, and what it is told.
 */

beforeEach(fn () => $this->travelTo('2026-12-12'));

it('exports a view in the order the address asks for', function () {
    $ada = Constituent::factory()->create(['first_name' => 'Ada', 'last_name' => 'Lovelace']);
    $grace = Constituent::factory()->create(['first_name' => 'Grace', 'last_name' => 'Hopper']);
    recordGift($ada, 5_000, giftDate: '2026-10-01');
    recordGift($grace, 9_000, giftDate: '2026-10-01');

    $byGiving = $this->actingAs(User::factory()->create())
        ->get('/reports/active-donors/export?sort=lifetime_cents:desc')
        ->assertOk()
        ->assertDownload('all-active-donors-2026-12-12.csv')
        ->streamedContent();
    $searched = $this->get('/reports/active-donors/export?search=lovelace')->assertOk()->streamedContent();

    expect(array_slice(explode("\n", $byGiving), 1, 2))->sequence(
        fn ($row) => $row->toStartWith('"Grace Hopper"'),
        fn ($row) => $row->toStartWith('"Ada Lovelace"'),
    )->and(explode("\n", $searched))->toHaveCount(3)
        ->and($searched)->toContain('"Ada Lovelace"')->not->toContain('Hopper');
});

it('passes over an order the table does not offer', function (string $sort) {
    $ada = Constituent::factory()->create(['first_name' => 'Ada', 'last_name' => 'Lovelace']);
    $grace = Constituent::factory()->create(['first_name' => 'Grace', 'last_name' => 'Hopper']);
    recordGift($ada, 5_000, giftDate: '2026-10-01');
    recordGift($grace, 9_000, giftDate: '2026-10-01');

    $file = $this->actingAs(User::factory()->create())
        ->get('/reports/active-donors/export?'.$sort)
        ->assertOk()
        ->streamedContent();

    expect(array_slice(explode("\n", $file), 1, 2))->sequence(
        fn ($row) => $row->toStartWith('"Grace Hopper"'),
        fn ($row) => $row->toStartWith('"Ada Lovelace"'),
    );
})->with([
    'a column that is not in the table' => 'sort=password:desc',
    'a direction that is neither' => 'sort=display_name:sideways',
    'a list' => 'sort[]=display_name',
]);

it('answers not found for a view or a check there is none of', function (string $address) {
    $this->actingAs(User::factory()->create())->get($address)->assertNotFound();
})->with([
    'a view that is not pinned' => '/reports/everyone/export',
    'a view named with a path' => '/reports/..%2Fsettings/export',
    'a check that is not kept' => '/data-health/everything/export',
    'duplicates, which have a page of their own' => '/data-health/likely-duplicates/export',
]);

it('exports for every role that may open the page, and for no one else', function (UserRole $role, string $address, int $status) {
    $this->actingAs(User::factory()->role($role)->create())->get($address)->assertStatus($status);
})->with([
    'a viewer, a view' => [UserRole::Viewer, '/reports/lybunt/export', 200],
    'finance, a view' => [UserRole::Finance, '/reports/unacknowledged-gifts/export', 200],
    'finance, a check' => [UserRole::Finance, '/data-health/incomplete-name/export', 200],
    'a viewer, a check' => [UserRole::Viewer, '/data-health/incomplete-name/export', 403],
]);

it('sends someone who is not signed in to sign in', function (string $address) {
    User::factory()->create();

    $this->get($address)->assertRedirect('/login');
})->with(['/reports/lybunt/export', '/data-health/incomplete-name/export']);

it('sends someone who has been deactivated to sign in, with no file', function () {
    $this->actingAs(User::factory()->deactivated()->create())->get('/reports/lybunt/export')->assertRedirect('/login');
});
