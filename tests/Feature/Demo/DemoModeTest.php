<?php

declare(strict_types=1);

use App\Actions\Imports\Migrations\StartImportMigrationAction;
use App\Actions\Imports\StartSourceImportAction;
use App\Actions\Organization\RequireTwoStepSignInAction;
use App\Actions\Users\ChangeUserRoleAction;
use App\Actions\Users\DeactivateUserAction;
use App\Actions\Users\InviteUserAction;
use App\Actions\Users\ResetPasswordAction;
use App\Actions\Users\UpdateTwoStepSignInAction;
use App\Enums\DemoAccount;
use App\Enums\ExtensionKind;
use App\Enums\ImportType;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Exceptions\InvariantViolationException;
use App\Filament\Auth\RequestPasswordReset;
use App\Filament\Auth\ResetPassword;
use App\Filament\Pages\Imports;
use App\Filament\Pages\TeamAndAccess;
use App\Filament\Resources\Gifts\Pages\ViewGift;
use App\Models\Constituent;
use App\Models\EmailAddress;
use App\Models\ImportMigration;
use App\Models\ImportRun;
use App\Models\User;
use App\Services\Auth\TwoStepSignIn;
use App\Services\Extensions\ExtensionRegistry;
use App\Services\Imports\ImportSourceManager;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Console\Scheduling\Event as ScheduledTask;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification as Notifications;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Tests\Fixtures\Demo\BootsInDemoMode;
use Tests\Fixtures\Extensions\KindedExtension;
use Tests\Fixtures\FakeImportSource;

uses(BootsInDemoMode::class);

/*
 * A public demo, with DONOROS_DEMO_MODE on: it says what it is, sends
 * nothing out, and keeps its four accounts as they are for the next
 * visitor.
 */

/**
 * One of the demo's accounts, as the demo nonprofit's seeder makes it.
 */
function demoAccount(DemoAccount $account = DemoAccount::Admin): User
{
    return User::factory()->role($account->role())->create(['name' => $account->displayName(), 'email' => $account->email()]);
}

/**
 * The messages the mailer has handed on to be delivered.
 */
function deliveredMail(): int
{
    return Mail::mailer()->getSymfonyTransport()->messages()->count();
}

beforeEach(function () {
    organizationReadyForReceipts();
});

it('says on every workspace page that this is a public demo and when its data resets', function () {
    $this->actingAs(demoAccount())
        ->get('/')
        ->assertOk()
        ->assertSeeInOrder(['Public demo', 'Sample data resets every 6 hours', 'Nothing is emailed or charged']);
});

it('says so on a public page as well', function () {
    demoAccount();

    $this->get('/give')
        ->assertSeeInOrder(['Public demo', 'Sample data resets every 6 hours. Nothing is emailed or charged']);
});

it('holds an invitation back, tells the admin so, and still invites the person', function () {
    Livewire::actingAs(demoAccount())
        ->test(TeamAndAccess::class)
        ->callAction('invite', data: ['name' => 'Grace Hopper', 'email' => 'grace@example.org', 'role' => UserRole::Development->value])
        ->assertHasNoFormErrors()
        ->assertNotified(
            Notification::make()
                ->info()
                ->title('No email was sent')
                ->body('The public demo does not send email. Everything else worked as it would.'),
        );

    expect(deliveredMail())->toBe(0)
        ->and(User::query()->where('email', 'grace@example.org')->sole()->status())->toBe(UserStatus::Invited);
});

it('offers to email a receipt as an installation that sends email does, holds it back, and says so', function () {
    $donor = Constituent::factory()->create();
    EmailAddress::factory()->primary()->create(['constituent_id' => $donor->id]);

    Livewire::actingAs(demoAccount())
        ->test(ViewGift::class, ['record' => recordGift($donor, 12_500)->id])
        ->mountAction('issueReceipt')
        ->assertSchemaStateSet(['delivery' => 'email'])
        ->callMountedAction()
        ->assertHasNoFormErrors()
        ->assertNotified('No email was sent');

    // The receipt is shown as it would be had the message gone.
    expect(deliveredMail())->toBe(0);
    $this->assertDatabaseHas('receipts', [
        'receipt_number' => 1,
        'emailed_to' => $donor->primaryEmail->email,
        'email_queued_at' => null,
        'email_failed_at' => null,
    ]);
});

it('holds back mail that is sent where nobody is watching, and leaves no notice', function () {
    app(InviteUserAction::class)->handle('Grace Hopper', 'grace@example.org', UserRole::Development);

    expect(deliveredMail())->toBe(0);
    Notification::assertNotNotified();
});

it('sends no password reset link, and answers the same for every address', function (string $email) {
    Notifications::fake();
    demoAccount();

    Livewire::test(RequestPasswordReset::class)
        ->fillForm(['email' => $email])
        ->call('request')
        ->assertHasNoFormErrors()
        ->assertNotified(
            Notification::make()
                ->info()
                ->title('No email was sent')
                ->body('The public demo does not send email. Choose a role on the sign-in page instead.'),
        );

    Notifications::assertNothingSent();
    expect(DB::table('password_reset_tokens')->count())->toBe(0);
})->with([
    'a demo account' => ['admin@example.org'],
    'an address with no account' => ['nobody@example.org'],
]);

it('refuses to change a demo account\'s role, and says why', function () {
    $admin = demoAccount();
    User::factory()->create();

    expect(fn () => app(ChangeUserRoleAction::class)->handle($admin, UserRole::Viewer))
        ->toThrow(InvariantViolationException::class, 'Demo Admin is a demo account. Demo accounts stay as they are, so that the next visitor can use them.');

    expect($admin->refresh()->role)->toBe(UserRole::Admin);
});

it('refuses to deactivate a demo account', function () {
    $viewer = demoAccount(DemoAccount::Viewer);

    expect(fn () => app(DeactivateUserAction::class)->deactivate($viewer))
        ->toThrow(InvariantViolationException::class, 'Demo Viewer is a demo account.');

    expect($viewer->refresh()->status())->toBe(UserStatus::Active);
});

it('refuses to change a demo account\'s password, even through a reset link', function () {
    $finance = demoAccount(DemoAccount::Finance);
    $token = Password::broker()->createToken($finance);

    Livewire::test(ResetPassword::class, ['email' => $finance->email, 'token' => $token])
        ->fillForm(['password' => 'a brand new password', 'passwordConfirmation' => 'a brand new password'])
        ->call('resetPassword')
        ->assertNotified('This link can no longer be used')
        ->assertNoRedirect();

    expect(fn () => app(ResetPasswordAction::class)->handle($finance, 'a brand new password'))
        ->toThrow(InvariantViolationException::class, 'Demo Finance is a demo account.');

    expect(Hash::check('password', $finance->refresh()->password))->toBeTrue();
});

it('marks the demo accounts on Team & Access and offers no way to change them', function () {
    $admin = demoAccount();
    $viewer = demoAccount(DemoAccount::Viewer);

    Livewire::actingAs($admin)
        ->test(TeamAndAccess::class)
        ->assertSeeInOrder(['Demo Viewer', 'viewer@example.org · Demo account, which stays as it is'])
        ->assertTableActionHidden('changeRole', $viewer)
        ->assertTableActionHidden('deactivate', $viewer);
});

it('still lets a visitor change an account that is not the demo\'s', function () {
    $grace = User::factory()->finance()->create(['name' => 'Grace Hopper']);

    Livewire::actingAs(demoAccount())
        ->test(TeamAndAccess::class)
        ->assertDontSee('grace@example.org · Demo account')
        ->callTableAction('deactivate', $grace)
        ->assertNotified('Grace Hopper can no longer sign in');

    expect($grace->refresh()->status())->toBe(UserStatus::Deactivated);
});

it('keeps setup closed while there are no accounts, as there are none during a reset', function () {
    $this->get('/')->assertRedirect('/login');
    $this->get('/setup')->assertRedirect('/login');

    $this->post('/setup', [
        'name' => 'Mallory',
        'email' => 'mallory@example.org',
        'password' => 'correct horse battery',
        'password_confirmation' => 'correct horse battery',
        'organization_name' => 'Mallory and Company',
        'fiscal_year_start_month' => '1',
        'fund_name' => 'General Fund',
    ])->assertNotFound();

    expect(User::query()->count())->toBe(0);
});

it('tells a visitor who arrives while the tables are gone that the demo is being reset', function () {
    Schema::rename('giving_pages', 'giving_pages_being_reset');

    $this->get('/give')
        ->assertStatus(503)
        ->assertHeader('Retry-After', '60')
        ->assertSeeInOrder(['The demo is being reset', 'Its sample data is put back every 6 hours', 'This page tries again on its own.']);
});

it('offers no source to import from, and refuses to read one', function () {
    FakeImportSource::install([ImportType::Constituents->value => [['legacy_id' => 'N-1', 'last_name' => 'Lovelace']]]);

    expect(app(ImportSourceManager::class)->available())->toBe([])
        ->and(fn () => app(StartSourceImportAction::class)->handle(FakeImportSource::KEY, ImportType::Constituents))
        ->toThrow(InvariantViolationException::class, 'DonorOS cannot read from that source here.')
        ->and(fn () => app(StartImportMigrationAction::class)->handle(FakeImportSource::KEY, [ImportType::Constituents]))
        ->toThrow(InvariantViolationException::class, 'DonorOS cannot read from that source here.')
        ->and(ImportRun::query()->count())->toBe(0)
        ->and(ImportMigration::query()->count())->toBe(0);
});

it('lists no migration source under Imports, turned on or not', function () {
    $registry = new ExtensionRegistry(config());
    $this->app->instance(ExtensionRegistry::class, $registry);
    $registry->register(new KindedExtension('willow', 'Willow Records', ExtensionKind::MigrationSource));

    Livewire::actingAs(demoAccount())->test(Imports::class)
        ->assertOk()
        ->assertDontSee('Willow Records')
        ->assertDontSee('Other systems');
});

it('puts its data back every six hours', function () {
    $reset = collect(app(Schedule::class)->events())
        ->sole(fn (ScheduledTask $task): bool => str_contains((string) $task->command, 'donoros:demo-reset'));

    expect($reset->expression)->toBe('0 */6 * * *')
        ->and((string) $reset->command)->toEndWith('donoros:demo-reset --force');
});

it('offers no two-step sign-in, since its accounts are shared', function () {
    $admin = demoAccount(DemoAccount::Admin);

    $this->actingAs($admin)->get('/account/sign-in-security')->assertNotFound();

    expect(app(TwoStepSignIn::class)->isOffered())->toBeFalse()
        ->and(Filament::getPanel('app')->getMultiFactorAuthenticationProviders())->toBe([])
        ->and(fn () => app(RequireTwoStepSignInAction::class)->handle(true))
        ->toThrow(InvariantViolationException::class, 'The public demo has no two-step sign-in')
        ->and(fn () => app(UpdateTwoStepSignInAction::class)->saveAppSecret($admin, 'JBSWY3DPEHPK3PXP'))
        ->toThrow(InvariantViolationException::class, 'is a demo account');

    Livewire::actingAs($admin)->test(TeamAndAccess::class)
        ->assertActionHidden('twoStepRule')
        ->assertDontSee('Two-step sign-in');
});
