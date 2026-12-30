<?php

declare(strict_types=1);

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Filament\Pages\TeamAndAccess;
use App\Mail\InvitationMail;
use App\Models\User;
use App\Services\Auth\TwoStepSignIn;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Mail;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/**
 * Team & Access, opened by an admin.
 */
function teamAndAccess(?User $admin = null): Testable
{
    return Livewire::actingAs($admin ?? User::factory()->create(['name' => 'Ada Lovelace']))->test(TeamAndAccess::class);
}

/**
 * The notice shown when a rule refuses what was asked.
 */
function refusal(string $reason): Notification
{
    return Notification::make()->danger()->title('That could not be saved')->body($reason);
}

beforeEach(function () {
    $this->travelTo('2026-12-12 10:00:00');
    Mail::fake();
});

it('lists everyone with their role, status, and last sign-in', function () {
    $admin = User::factory()->create(['name' => 'Ada Lovelace', 'email' => 'ada@example.org', 'last_login_at' => '2026-12-12 08:00:00']);
    $invited = User::factory()->invited()->finance()->create(['name' => 'Grace Hopper']);
    $deactivated = User::factory()->deactivated()->viewer()->create(['name' => 'Alan Turing']);

    teamAndAccess($admin)
        ->assertCanSeeTableRecords([$admin, $invited, $deactivated])
        ->assertSeeInOrder(['Ada Lovelace', 'ada@example.org', 'Admin', 'Active', '2 hours ago'])
        ->assertSeeInOrder(['Alan Turing', 'Viewer', 'Deactivated', 'Never'])
        ->assertSeeInOrder(['Grace Hopper', 'Finance', 'Invited', 'Never']);
});

it('invites someone and sends them a link', function () {
    emailIsSetUp();

    teamAndAccess()
        ->mountAction('invite')
        ->assertMountedActionModalSee(['They are emailed a link to choose their password.', 'Send invitation'])
        ->setActionData(['name' => 'Grace Hopper', 'email' => 'grace@example.org', 'role' => UserRole::Development->value])
        ->callMountedAction()
        ->assertHasNoFormErrors()
        ->assertNotified(
            Notification::make()
                ->success()
                ->title('Invitation sent to grace@example.org')
                ->body('If it does not arrive, copy the invitation link from the list and send it yourself.'),
        );

    $grace = User::query()->where('email', 'grace@example.org')->firstOrFail();

    expect($grace)
        ->role->toBe(UserRole::Development)
        ->status()->toBe(UserStatus::Invited);
    Mail::assertQueued(InvitationMail::class, fn (InvitationMail $mail): bool => $mail->hasTo('grace@example.org'));
});

it('asks for what an invitation needs', function (array $data, array $errors) {
    teamAndAccess()
        ->callAction('invite', data: ['name' => 'Grace Hopper', 'email' => 'grace@example.org', 'role' => UserRole::Viewer->value, ...$data])
        ->assertHasFormErrors($errors);

    $this->assertDatabaseCount('users', 1);
})->with([
    'no name' => [['name' => ''], ['name' => 'required']],
    'no email' => [['email' => ''], ['email' => 'required']],
    'an address that is not one' => [['email' => 'grace'], ['email' => 'email']],
    'no role' => [['role' => null], ['role' => 'required']],
]);

it('says so when the address already has an account, and keeps what was typed', function () {
    User::factory()->create(['email' => 'grace@example.org']);

    teamAndAccess()
        ->callAction('invite', data: ['name' => 'Grace Hopper', 'email' => 'grace@example.org', 'role' => UserRole::Viewer->value])
        ->assertNotified(refusal('grace@example.org already has an account.'))
        ->assertActionMounted('invite');

    Mail::assertNothingQueued();
});

it('says that nothing was emailed, and where the link is, until the installation sends email', function (string $mailer) {
    config(['mail.default' => $mailer]);

    teamAndAccess()
        ->mountAction('invite')
        ->assertMountedActionModalSee(['DonorOS is not set up to send email, so nothing is emailed', 'Create invitation'])
        ->assertMountedActionModalDontSee(['They are emailed a link', 'Send invitation'])
        ->setActionData(['name' => 'Grace Hopper', 'email' => 'grace@example.org', 'role' => UserRole::Development->value])
        ->callMountedAction()
        ->assertHasNoFormErrors()
        ->assertNotified(
            Notification::make()
                ->success()
                ->title('Invitation ready for Grace Hopper')
                ->body('DonorOS is not set up to send email, so nothing was emailed. Copy the invitation link from the list and send it yourself.'),
        )
        ->assertNotNotified('Invitation sent to grace@example.org');

    $grace = User::query()->where('email', 'grace@example.org')->firstOrFail();

    expect($grace->status())->toBe(UserStatus::Invited);

    teamAndAccess()
        ->mountTableAction('invitationLink', $grace)
        ->assertMountedActionModalSee(["/invitation/{$grace->id}?expires=", 'Renew the link'])
        ->assertMountedActionModalDontSee('Email it again');
})->with(['log', 'array']);

it('renews an invitation\'s link, and says that nothing was emailed, until the installation sends email', function () {
    $grace = User::factory()->invited()->viewer()->create(['name' => 'Grace Hopper', 'email' => 'grace@example.org', 'invited_at' => '2026-12-01 10:00:00']);

    teamAndAccess()
        ->mountTableAction('invitationLink', $grace)
        ->callMountedTableAction()
        ->assertNotified(
            Notification::make()
                ->success()
                ->title('Invitation link renewed for Grace Hopper')
                ->body('DonorOS is not set up to send email, so nothing was emailed. Copy the invitation link from the list and send it yourself.'),
        )
        ->assertNotNotified('Invitation sent to grace@example.org');

    expect($grace->refresh()->invited_at->toDateString())->toBe('2026-12-12');
});

it('shows an invitation\'s link to copy, and sends it again', function () {
    emailIsSetUp();
    $grace = User::factory()->invited()->viewer()->create(['email' => 'grace@example.org', 'invited_at' => '2026-12-01 10:00:00']);

    teamAndAccess()
        ->mountTableAction('invitationLink', $grace)
        ->assertMountedActionModalSee("/invitation/{$grace->id}?expires=")
        ->assertMountedActionModalSee(['Works until December 8, 2026', 'Email it again'])
        ->callMountedTableAction()
        ->assertNotified('Invitation sent to grace@example.org');

    expect($grace->refresh()->invited_at->toDateString())->toBe('2026-12-12');
    Mail::assertQueued(InvitationMail::class);
});

it('offers each person only what applies to them', function () {
    $admin = User::factory()->create();
    $active = User::factory()->finance()->create();
    $invited = User::factory()->invited()->viewer()->create();
    $deactivated = User::factory()->deactivated()->viewer()->create();

    teamAndAccess($admin)
        ->assertTableActionVisible('changeRole', $active)
        ->assertTableActionVisible('deactivate', $active)
        ->assertTableActionHidden('invitationLink', $active)
        ->assertTableActionHidden('reactivate', $active)
        ->assertTableActionVisible('invitationLink', $invited)
        ->assertTableActionVisible('deactivate', $invited)
        ->assertTableActionHidden('changeRole', $deactivated)
        ->assertTableActionHidden('deactivate', $deactivated)
        ->assertTableActionHidden('invitationLink', $deactivated)
        ->assertTableActionVisible('reactivate', $deactivated);
});

it('changes a role', function () {
    $grace = User::factory()->viewer()->create(['name' => 'Grace Hopper']);

    teamAndAccess()
        ->mountTableAction('changeRole', $grace)
        ->assertSchemaStateSet(['role' => UserRole::Viewer])
        ->setTableActionData(['role' => UserRole::Finance->value])
        ->callMountedTableAction()
        ->assertNotified('Grace Hopper is now Finance');

    expect($grace->refresh()->role)->toBe(UserRole::Finance);
});

it('deactivates someone and reactivates them', function () {
    $grace = User::factory()->finance()->create(['name' => 'Grace Hopper']);

    teamAndAccess()
        ->callTableAction('deactivate', $grace)
        ->assertNotified('Grace Hopper can no longer sign in');

    expect($grace->refresh()->status())->toBe(UserStatus::Deactivated);

    teamAndAccess()
        ->callTableAction('reactivate', $grace)
        ->assertNotified('Grace Hopper can sign in again');

    expect($grace->refresh()->status())->toBe(UserStatus::Active);
});

it('refuses to demote or deactivate the only admin, and says why', function () {
    $ada = User::factory()->create(['name' => 'Ada Lovelace']);
    User::factory()->development()->create();

    teamAndAccess($ada)
        ->callTableAction('changeRole', $ada, data: ['role' => UserRole::Viewer->value])
        ->assertNotified(refusal('Ada Lovelace is the only admin. Make someone else an admin first.'));

    teamAndAccess($ada)
        ->callTableAction('deactivate', $ada)
        ->assertNotified(refusal('Ada Lovelace is the only admin. Make someone else an admin first.'));

    expect($ada->refresh())
        ->role->toBe(UserRole::Admin)
        ->isActive()->toBeTrue();
});

it('is closed to everyone but an admin', function (UserRole $role) {
    Livewire::actingAs(User::factory()->role($role)->create())->test(TeamAndAccess::class)->assertForbidden();
})->with([
    'development staff' => [UserRole::Development],
    'finance' => [UserRole::Finance],
    'viewer' => [UserRole::Viewer],
]);

it('stops answering an admin who is demoted while the page is open', function () {
    $ada = User::factory()->create();
    User::factory()->create();
    $grace = User::factory()->viewer()->create();
    $page = teamAndAccess($ada);

    $ada->forceFill(['role' => UserRole::Viewer])->save();

    $page->call('mountTableAction', 'deactivate', (string) $grace->id)->assertForbidden();

    expect($grace->refresh()->isActive())->toBeTrue();
});

describe('two-step sign-in', function () {
    it('shows who uses it, and how', function () {
        config(['mail.default' => 'smtp']);
        User::factory()->withAuthenticatorApp()->create(['name' => 'Grace Hopper']);
        User::factory()->withEmailCodes()->create(['name' => 'Alan Turing']);

        teamAndAccess()
            ->assertSeeInOrder(['Ada Lovelace', 'Off'])
            ->assertSeeInOrder(['Alan Turing', 'Code by email'])
            ->assertSeeInOrder(['Grace Hopper', 'Authenticator app']);
    });

    it('turns it off for someone who has lost their phone, and for nobody who does not use it', function () {
        $grace = User::factory()->withAuthenticatorApp()->withEmailCodes()->create(['name' => 'Grace Hopper']);
        $grace->saveAppAuthenticationRecoveryCodes(['a-hash']);
        $alan = User::factory()->create(['name' => 'Alan Turing']);

        teamAndAccess()
            ->assertTableActionHidden('turnOffTwoStep', $alan)
            ->callTableAction('turnOffTwoStep', $grace)
            ->assertNotified('Grace Hopper now signs in with a password alone');

        $grace->refresh();

        expect($grace->getAppAuthenticationSecret())->toBeNull()
            ->and($grace->getAppAuthenticationRecoveryCodes())->toBeNull()
            ->and($grace->hasEmailAuthentication())->toBeFalse();
    });

    it('asks it of everyone, or leaves it to each person', function () {
        organizationReadyForReceipts();

        teamAndAccess()
            ->callAction('twoStepRule', data: ['required' => true])
            ->assertNotified('Everyone is now asked to use two-step sign-in');

        expect(app(TwoStepSignIn::class)->isRequired())->toBeTrue();

        teamAndAccess(User::factory()->withAuthenticatorApp()->create())
            ->mountAction('twoStepRule')
            ->assertActionDataSet(['required' => true])
            ->setActionData(['required' => false])
            ->callMountedAction()
            ->assertNotified('Two-step sign-in is each person\'s choice');

        expect(app(TwoStepSignIn::class)->isRequired())->toBeFalse();
    });
});
