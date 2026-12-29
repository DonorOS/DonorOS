<?php

declare(strict_types=1);

use App\Actions\Organization\RequireTwoStepSignInAction;
use App\Filament\Pages\SignInSecurity;
use App\Livewire\QuickGift;
use App\Models\User;
use App\Services\Auth\TwoStepSignIn;
use Filament\Actions\Testing\TestAction;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Auth\MultiFactor\Email\Notifications\VerifyEmailAuthentication;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * Sign-in security: where a person turns two-step sign-in on for their own
 * account, and where they are brought when the organization asks it of
 * everyone.
 */

function signInSecurity(User $user): Testable
{
    return Livewire::actingAs($user)->test(SignInSecurity::class);
}

/**
 * Open the dialog that sets up an authenticator app, and read the secret
 * it shows as a QR code.
 *
 * @return array{Testable, string}
 */
function beginAuthenticatorSetUp(User $user): array
{
    $page = signInSecurity($user)->mountAction(TestAction::make('setUpAppAuthentication')->schemaComponent('app', schema: 'content'));

    return [$page, decrypt($page->instance()->mountedActions[0]['arguments']['encrypted'])['secret']];
}

beforeEach(function () {
    $this->travelTo('2026-12-12 10:00:00');
    organizationReadyForReceipts();
});

it('offers an authenticator app, and a code by email once email can be sent', function (string $mailer, bool $emailOffered) {
    config(['mail.default' => $mailer]);

    $page = signInSecurity(User::factory()->viewer()->create())
        ->assertOk()
        ->assertSee('Two-step sign-in')
        ->assertSee('Authenticator app');

    $emailOffered ? $page->assertSee('Code by email') : $page->assertDontSee('Code by email');
})->with([
    'a mail provider' => ['smtp', true],
    'email written to the log' => ['log', false],
]);

it('turns on an authenticator app for the person who proves their password and a code from it', function () {
    $user = User::factory()->finance()->create();
    [$page, $secret] = beginAuthenticatorSetUp($user);

    $page->setActionData(['password' => 'password', 'code' => AppAuthentication::make()->getCurrentCode($user, $secret)])
        ->callMountedAction()
        ->assertHasNoErrors();

    $user->refresh();
    $stored = DB::table('users')->where('id', $user->id)->first();

    expect($user->getAppAuthenticationSecret())->toBe($secret)
        ->and(app(TwoStepSignIn::class)->usesApp($user))->toBeTrue()
        ->and($user->getAppAuthenticationRecoveryCodes())->toHaveCount(8)
        ->and($stored->app_authentication_secret)->not->toContain($secret)
        ->and($user->toArray())->not->toHaveKeys(['app_authentication_secret', 'app_authentication_recovery_codes']);
});

it('turns nothing on for a wrong password or a wrong code', function (array $entered) {
    $user = User::factory()->create();
    [$page, $secret] = beginAuthenticatorSetUp($user);

    $page->setActionData(['password' => 'password', 'code' => AppAuthentication::make()->getCurrentCode($user, $secret), ...$entered])
        ->callMountedAction()
        ->assertHasErrors();

    expect($user->refresh()->getAppAuthenticationSecret())->toBeNull();
})->with([
    'a wrong password' => [['password' => 'not my password']],
    'a wrong code' => [['code' => '000000']],
]);

it('turns on a code by email for the person who enters the one just sent', function () {
    config(['mail.default' => 'smtp']);
    Notification::fake();
    $user = User::factory()->create();

    $page = signInSecurity($user)->mountAction(TestAction::make('setUpEmailAuthentication')->schemaComponent('email_code', schema: 'content'));

    $code = null;
    Notification::assertSentTo($user, function (VerifyEmailAuthentication $notification) use (&$code): bool {
        $code = $notification->code;

        return true;
    });

    $page->setActionData(['code' => $code])->callMountedAction()->assertHasNoErrors();

    expect($user->refresh()->hasEmailAuthentication())->toBeTrue();
});

it('lets a person turn the authenticator app off with their password and a code', function () {
    $user = User::factory()->withAuthenticatorApp()->create();
    $user->saveAppAuthenticationRecoveryCodes([Hash::make('first-code')]);

    signInSecurity($user)
        ->mountAction(TestAction::make('disableAppAuthentication')->schemaComponent('app', schema: 'content'))
        ->setActionData(['password' => 'password', 'code' => AppAuthentication::make()->getCurrentCode($user)])
        ->callMountedAction()
        ->assertHasNoErrors();

    expect($user->refresh()->getAppAuthenticationSecret())->toBeNull()
        ->and($user->getAppAuthenticationRecoveryCodes())->toBeNull();
});

describe('where the organization asks it of everyone', function () {
    beforeEach(function () {
        app(RequireTwoStepSignInAction::class)->handle(true);
    });

    it('takes a person who has not set it up to Sign-in security, whatever they ask for', function (string $path) {
        $this->actingAs(User::factory()->development()->create())
            ->get($path)
            ->assertRedirect(SignInSecurity::getUrl());
    })->with(['/', '/people', '/settings/team']);

    it('tells them why they are there, and still lets them sign out', function () {
        $user = User::factory()->create();

        $this->actingAs($user)->get(SignInSecurity::getUrl())
            ->assertOk()
            ->assertSee('Riverbend Community Fund asks everyone to use two-step sign-in.');

        $this->post(route('filament.app.auth.logout'))->assertRedirect();
        $this->assertGuest();
    });

    it('shows them nothing else of the workspace until they have: no Quick Gift, no search, no sidebar', function () {
        $this->actingAs(User::factory()->finance()->create())->get(SignInSecurity::getUrl())
            ->assertOk()
            ->assertSeeLivewire(SignInSecurity::class)
            ->assertDontSeeLivewire(QuickGift::class)
            ->assertDontSee('fi-global-search', escape: false)
            ->assertDontSee('fi-sidebar', escape: false);

        $this->actingAs(User::factory()->finance()->withAuthenticatorApp()->create())->get(SignInSecurity::getUrl())
            ->assertOk()
            ->assertSeeLivewire(QuickGift::class)
            ->assertSee('fi-sidebar', escape: false);
    });

    it('lets a person through once they have set it up', function () {
        $this->actingAs(User::factory()->withAuthenticatorApp()->create())->get('/')->assertOk();
    });

    it('brings a person back to the page they asked for', function () {
        $user = User::factory()->create();
        $this->actingAs($user)->get('/people')->assertRedirect(SignInSecurity::getUrl());

        $user->saveAppAuthenticationSecret('JBSWY3DPEHPK3PXP');

        signInSecurity($user)
            ->assertDontSee('asks everyone to use two-step sign-in')
            ->callAction(TestAction::make('continue')->schemaComponent('continue', schema: 'content'))
            ->assertRedirect('/people');
    });
});

it('asks nothing of anyone until an admin asks it of everyone', function () {
    $this->actingAs(User::factory()->viewer()->create())->get('/')->assertOk();
});
