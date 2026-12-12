<?php

declare(strict_types=1);

use App\Actions\Users\AcceptInvitationAction;
use App\Actions\Users\ChangeUserRoleAction;
use App\Actions\Users\CreateUserAction;
use App\Actions\Users\DeactivateUserAction;
use App\Actions\Users\InviteUserAction;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Exceptions\InvariantViolationException;
use App\Mail\InvitationMail;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;

beforeEach(function () {
    Mail::fake();
});

it('creates an account that can be signed in to', function () {
    $user = app(CreateUserAction::class)->handle('  Grace   Hopper ', ' Grace@Example.org ', UserRole::Admin, 'a-long-password');

    expect($user->refresh())
        ->name->toBe('Grace Hopper')
        ->email->toBe('grace@example.org')
        ->role->toBe(UserRole::Admin)
        ->status()->toBe(UserStatus::Active)
        ->and(Hash::check('a-long-password', $user->password))->toBeTrue();
});

it('refuses an account it cannot create', function (array $details, string $refusal) {
    User::factory()->create(['email' => 'taken@example.org']);

    expect(fn () => app(CreateUserAction::class)->handle(...[
        'name' => 'Grace Hopper', 'email' => 'grace@example.org', 'role' => UserRole::Viewer, 'password' => 'a-long-password', ...$details,
    ]))->toThrow(InvariantViolationException::class, $refusal);

    $this->assertDatabaseCount('users', 1);
})->with([
    'no name' => [['name' => '  '], 'Enter the person\'s name.'],
    'an address that is not one' => [['email' => 'grace at example'], 'Enter a valid email address.'],
    'an address in use' => [['email' => 'Taken@example.org'], 'taken@example.org already has an account.'],
    'no password' => [['password' => ''], 'Enter a password.'],
]);

it('invites someone with an account nobody can sign in to yet', function () {
    $this->travelTo('2026-12-12 10:00:00');

    $user = app(InviteUserAction::class)->handle('Grace Hopper', 'grace@example.org', UserRole::Finance);

    expect($user->refresh())
        ->role->toBe(UserRole::Finance)
        ->status()->toBe(UserStatus::Invited)
        ->invited_at->toDateTimeString()->toBe('2026-12-12 10:00:00');

    Mail::assertQueued(InvitationMail::class, fn (InvitationMail $mail): bool => $mail->hasTo('grace@example.org') && $mail->user->is($user));
});

it('writes an invitation that says who it is from and where to go', function () {
    $this->travelTo('2026-12-12 10:00:00');
    organizationReadyForReceipts();
    $user = User::factory()->invited()->role(UserRole::Development)->create(['name' => 'Grace Hopper']);

    $mail = new InvitationMail($user);

    $mail->assertHasSubject('You are invited to Riverbend Community Fund on DonorOS');
    $mail->assertSeeInOrderInHtml(['Hello Grace Hopper', 'as Development staff', 'Choose your password', 'December 19, 2026']);
    $mail->assertSeeInText('/invitation/'.$user->id.'?expires=');
});

it('sends an invitation again with a link that lasts a week from now', function () {
    $this->travelTo('2026-12-01 10:00:00');
    $user = app(InviteUserAction::class)->handle('Grace Hopper', 'grace@example.org', UserRole::Viewer);

    $this->travelTo('2026-12-12 10:00:00');
    app(InviteUserAction::class)->resend($user);

    expect($user->refresh()->invited_at->toDateString())->toBe('2026-12-12');
    Mail::assertQueuedCount(2);
});

it('refuses to send an invitation that is not waiting', function (Closure $user) {
    expect(fn () => app(InviteUserAction::class)->resend($user()))
        ->toThrow(InvariantViolationException::class, 'has no invitation waiting');

    Mail::assertNothingQueued();
})->with([
    'someone who accepted' => [fn () => User::factory()->create()],
    'someone deactivated' => [fn () => User::factory()->invited()->deactivated()->create()],
]);

it('accepts an invitation with the password that was chosen', function () {
    $user = User::factory()->invited()->viewer()->create();

    app(AcceptInvitationAction::class)->handle($user, 'a-long-password');

    expect($user->refresh())
        ->status()->toBe(UserStatus::Active)
        ->invited_at->toBeNull()
        ->email_verified_at->not->toBeNull()
        ->and(Hash::check('a-long-password', $user->password))->toBeTrue();
});

it('refuses an invitation that is closed', function (Closure $user) {
    expect(fn () => app(AcceptInvitationAction::class)->handle($user(), 'a-long-password'))
        ->toThrow(InvariantViolationException::class, 'This invitation is no longer open.');
})->with([
    'already accepted' => [fn () => User::factory()->create()],
    'deactivated' => [fn () => User::factory()->invited()->deactivated()->create()],
]);

it('changes a role', function () {
    User::factory()->create();
    $user = User::factory()->viewer()->create();

    app(ChangeUserRoleAction::class)->handle($user, UserRole::Development);

    expect($user->refresh()->role)->toBe(UserRole::Development);
});

it('deactivates a user and gives their access back', function () {
    $this->travelTo('2026-12-12 10:00:00');
    User::factory()->create();
    $user = User::factory()->finance()->create();

    app(DeactivateUserAction::class)->deactivate($user);

    expect($user->refresh())
        ->status()->toBe(UserStatus::Deactivated)
        ->deactivated_at->toDateTimeString()->toBe('2026-12-12 10:00:00')
        ->role->toBe(UserRole::Finance);

    app(DeactivateUserAction::class)->reactivate($user);

    expect($user->refresh()->status())->toBe(UserStatus::Active);
});

/*
 * The workspace always keeps one admin who can sign in. An admin who is
 * deactivated, or who has not accepted their invitation, cannot sign in and
 * so does not count.
 */

it('refuses to take the last admin away', function (Closure $others, Closure $change) {
    $admin = User::factory()->create(['name' => 'Ada Lovelace']);
    $others();

    expect(fn () => $change($admin))
        ->toThrow(InvariantViolationException::class, 'Ada Lovelace is the only admin. Make someone else an admin first.');

    expect($admin->refresh())
        ->role->toBe(UserRole::Admin)
        ->deactivated_at->toBeNull();
})->with([
    'alone' => [fn () => null],
    'beside staff who are not admins' => [fn () => User::factory()->development()->create()],
    'beside a deactivated admin' => [fn () => User::factory()->deactivated()->create()],
    'beside an admin who has not accepted' => [fn () => User::factory()->invited()->create()],
])->with([
    'by making them development staff' => [fn (User $admin) => app(ChangeUserRoleAction::class)->handle($admin, UserRole::Development)],
    'by making them a viewer' => [fn (User $admin) => app(ChangeUserRoleAction::class)->handle($admin, UserRole::Viewer)],
    'by deactivating them' => [fn (User $admin) => app(DeactivateUserAction::class)->deactivate($admin)],
]);

it('lets an admin go once another can sign in', function (Closure $change, Closure $expected) {
    $admin = User::factory()->create();
    User::factory()->create();

    $change($admin);

    expect($expected($admin->refresh()))->toBeTrue();
})->with([
    'demoted' => [
        fn (User $admin) => app(ChangeUserRoleAction::class)->handle($admin, UserRole::Finance),
        fn (User $admin): bool => $admin->role === UserRole::Finance,
    ],
    'deactivated' => [
        fn (User $admin) => app(DeactivateUserAction::class)->deactivate($admin),
        fn (User $admin): bool => ! $admin->isActive(),
    ],
]);

it('changes an admin who cannot sign in without counting them', function () {
    User::factory()->create();
    $invited = User::factory()->invited()->create();

    app(ChangeUserRoleAction::class)->handle($invited, UserRole::Viewer);

    expect($invited->refresh()->role)->toBe(UserRole::Viewer);
});
