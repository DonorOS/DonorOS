<?php

declare(strict_types=1);

use App\Filament\Auth\Login;
use App\Models\User;
use App\Services\Auth\SignInAttempts;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Auth\MultiFactor\Email\Notifications\VerifyEmailAuthentication;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

/*
 * Two-step sign-in: after the password, a code from the person's
 * authenticator app or from an email. Nobody is signed in until the second
 * step has been passed.
 */

function enterPassword(User $user): Testable
{
    return Livewire::test(Login::class)
        ->fillForm(['email' => $user->email, 'password' => 'password'])
        ->call('authenticate');
}

beforeEach(function () {
    $this->travelTo('2026-12-12 10:00:00');
    config(['auth.timebox_duration' => 0]);
});

it('signs in a person with no second step on their password alone', function () {
    $user = User::factory()->create();

    enterPassword($user)->assertHasNoFormErrors();

    $this->assertAuthenticatedAs($user);
});

it('asks for the code from an authenticator app, and signs in with it', function () {
    $user = User::factory()->withAuthenticatorApp()->create();

    $page = enterPassword($user)->assertHasNoFormErrors();
    $this->assertGuest();

    $page->set('data.multiFactor.app.code', '000000')->call('authenticate')->assertHasErrors();
    $this->assertGuest();

    $page->set('data.multiFactor.app.code', AppAuthentication::make()->getCurrentCode($user))->call('authenticate')->assertHasNoErrors();
    $this->assertAuthenticatedAs($user);
});

it('takes the code of the half minute before, and not an older one', function (int $halfMinutesAgo, bool $isTaken) {
    $user = User::factory()->withAuthenticatorApp()->create();
    $totp = app(Google2FA::class);
    $code = $totp->oathTotp((string) $user->getAppAuthenticationSecret(), (int) floor($totp->getTimestamp()) - $halfMinutesAgo);

    $page = enterPassword($user)->set('data.multiFactor.app.code', $code)->call('authenticate');

    $isTaken ? $this->assertAuthenticatedAs($user) : $this->assertGuest();
    $isTaken ? $page->assertHasNoErrors() : $page->assertHasErrors();
})->with([
    'the code before this one' => [1, true],
    'a code two minutes old' => [4, false],
    'a code four minutes old, which Filament would take' => [8, false],
]);

it('takes ten wrong codes for one address in an hour, and then not even the right one', function () {
    $user = User::factory()->withAuthenticatorApp()->create(['email' => 'ada@riverbend.example']);
    $app = AppAuthentication::make();
    $wrong = collect(['000000', '111111', '222222', '333333'])
        ->first(fn (string $code): bool => ! app(Google2FA::class)->verifyKey((string) $user->getAppAuthenticationSecret(), $code, 1));

    // Each try comes more than a minute after the last, so that Filament's own limit of five a minute never applies.
    $tryCode = function (string $code) use ($user): Testable {
        $this->travel(61)->seconds();

        return enterPassword($user)->set('data.multiFactor.app.code', $code)->call('authenticate');
    };

    foreach (range(1, SignInAttempts::MOST_CODES) as $try) {
        $tryCode($wrong)->assertHasErrors();
    }

    $tryCode($app->getCurrentCode($user))->assertHasNoErrors()->assertNotified();
    $this->assertGuest();

    $this->travel(SignInAttempts::CODE_WINDOW_MINUTES)->minutes();
    $tryCode($app->getCurrentCode($user))->assertHasNoErrors();
    $this->assertAuthenticatedAs($user);
});

it('starts the count of codes again once the person signs in', function () {
    $user = User::factory()->withAuthenticatorApp()->create();
    $attempts = app(SignInAttempts::class);
    foreach (range(1, SignInAttempts::MOST_CODES - 1) as $try) {
        $attempts->recordCode($user->email);
    }

    enterPassword($user)->set('data.multiFactor.app.code', AppAuthentication::make()->getCurrentCode($user))->call('authenticate')->assertHasNoErrors();
    $this->assertAuthenticatedAs($user);

    foreach (range(1, SignInAttempts::MOST_CODES) as $try) {
        $attempts->recordCode($user->email);
    }

    expect($attempts->tooManyCodes($user->email))->toBeTrue();
    $attempts->clear($user->email);
    expect($attempts->tooManyCodes($user->email))->toBeFalse();
});

it('takes a recovery code in place of the app, once', function () {
    $user = User::factory()->withAuthenticatorApp()->create();
    $user->saveAppAuthenticationRecoveryCodes([Hash::make('first-code'), Hash::make('second-code')]);

    $signInWith = fn (string $code): Testable => enterPassword($user)
        ->set('data.multiFactor.app.useRecoveryCode', true)
        ->set('data.multiFactor.app.recoveryCode', $code)
        ->call('authenticate');

    $signInWith('first-code')->assertHasNoErrors();
    $this->assertAuthenticatedAs($user);
    expect($user->refresh()->getAppAuthenticationRecoveryCodes())->toHaveCount(1);

    auth()->logout();
    $this->travel(2)->minutes();

    $signInWith('first-code')->assertHasErrors();
    $this->assertGuest();
});

it('emails a code to a person who chose that, and signs in with it', function () {
    config(['mail.default' => 'smtp']);
    Notification::fake();
    $user = User::factory()->withEmailCodes()->create();

    $page = enterPassword($user)->assertHasNoFormErrors();
    $this->assertGuest();

    $code = null;
    Notification::assertSentTo($user, function (VerifyEmailAuthentication $notification) use (&$code): bool {
        $code = $notification->code;

        return true;
    });

    $page->set('data.multiFactor.email_code.code', $code)->call('authenticate')->assertHasNoErrors();
    $this->assertAuthenticatedAs($user);
});

it('asks for no emailed code while the installation cannot send email', function () {
    config(['mail.default' => 'log']);
    Notification::fake();
    $user = User::factory()->withEmailCodes()->create();

    enterPassword($user)->assertHasNoFormErrors();

    $this->assertAuthenticatedAs($user);
    Notification::assertNothingSent();
});
