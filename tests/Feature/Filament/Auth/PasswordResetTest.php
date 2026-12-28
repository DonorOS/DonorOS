<?php

declare(strict_types=1);

use App\Actions\Users\ResetPasswordAction;
use App\Exceptions\InvariantViolationException;
use App\Filament\Auth\Login;
use App\Filament\Auth\RequestPasswordReset;
use App\Filament\Auth\ResetPassword;
use App\Models\User;
use App\Notifications\PasswordResetNotification;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * A user who has forgotten their password asks for a link by email and
 * chooses a new one from it. Only someone who could already sign in can.
 */

/**
 * Ask for a reset link for an address.
 */
function askForResetLink(string $email): Testable
{
    return Livewire::test(RequestPasswordReset::class)
        ->fillForm(['email' => $email])
        ->call('request');
}

/**
 * Open the page a reset link leads to and choose a password there.
 */
function chooseNewPassword(User $user, string $token, string $password = 'a brand new password', ?string $confirmation = null): Testable
{
    return Livewire::test(ResetPassword::class, ['email' => $user->email, 'token' => $token])
        ->fillForm(['password' => $password, 'passwordConfirmation' => $confirmation ?? $password])
        ->call('resetPassword');
}

beforeEach(function () {
    $this->travelTo('2026-12-12 10:00:00');
    organizationReadyForReceipts(name: 'Cedar Hollow Community Center');
    config(['auth.timebox_duration' => 0]);
    Notification::fake();
});

it('offers the way to a new password from the sign-in page', function () {
    User::factory()->create();

    $this->get('/login')->assertOk()->assertSee(url('/password-reset/request'), false);
    $this->get('/password-reset/request')->assertOk()->assertSee('Forgot password?');
});

it('emails a link to a user who can sign in', function () {
    $user = User::factory()->create(['name' => 'Grace Hopper', 'email' => 'grace@example.org']);

    askForResetLink('grace@example.org')
        ->assertNotified('Check your email')
        ->assertHasNoFormErrors();

    Notification::assertSentToTimes($user, PasswordResetNotification::class, 1);
    Notification::assertSentTo($user, function (PasswordResetNotification $notification) use ($user): bool {
        $mail = $notification->toMail($user);
        $html = (string) $mail->render();

        expect($mail->subject)->toBe('Choose a new password for Cedar Hollow Community Center on DonorOS')
            ->and($notification->url)->toStartWith(url('/password-reset/reset'))
            ->and($html)->toContain('Hello Grace Hopper,', 'Cedar Hollow Community Center', 'The link works for 60 minutes, and once.')
            ->and($html)->toContain(e($notification->url))
            ->and(Password::broker()->tokenExists($user, $notification->token))->toBeTrue();

        return true;
    });
});

it('keeps the link encrypted while the email waits on the queue', function () {
    expect(new PasswordResetNotification('a-token'))->toBeInstanceOf(ShouldBeEncrypted::class);
});

it('gives the same answer, and sends nothing, for an address that cannot be sent a link', function (Closure $email) {
    askForResetLink($email())
        ->assertNotified('Check your email')
        ->assertHasNoFormErrors();

    Notification::assertNothingSent();
    $this->assertDatabaseCount('password_reset_tokens', 0);
})->with([
    'no account' => [fn () => 'nobody@example.org'],
    'a deactivated account' => [fn () => User::factory()->deactivated()->create()->email],
    'an account still waiting on its invitation' => [fn () => User::factory()->invited()->create()->email],
]);

it('asks for an address before it sends anything', function () {
    askForResetLink('not an address')->assertHasFormErrors(['email']);

    Notification::assertNothingSent();
});

it('changes the password through the link, once', function () {
    Event::fake([PasswordReset::class]);
    $user = User::factory()->create();
    $before = $user->remember_token;
    $token = Password::broker()->createToken($user);

    chooseNewPassword($user, $token)
        ->assertNotified('Your password has been changed')
        ->assertRedirect(url('/login'));

    $user->refresh();

    expect(Hash::check('a brand new password', $user->password))->toBeTrue()
        ->and($user->remember_token)->not->toBe($before)
        ->and(Password::broker()->tokenExists($user, $token))->toBeFalse();
    Event::assertDispatched(PasswordReset::class, fn (PasswordReset $event): bool => $user->is($event->user));

    chooseNewPassword($user, $token, 'another password again')->assertNotified('This link can no longer be used');

    expect(Hash::check('a brand new password', $user->refresh()->password))->toBeTrue();
});

it('signs the user in with the new password and no longer with the old one', function () {
    $user = User::factory()->create();
    chooseNewPassword($user, Password::broker()->createToken($user));

    Livewire::test(Login::class)
        ->fillForm(['email' => $user->email, 'password' => 'password'])
        ->call('authenticate')
        ->assertHasFormErrors(['email']);
    $this->assertGuest();

    Livewire::test(Login::class)
        ->fillForm(['email' => $user->email, 'password' => 'a brand new password'])
        ->call('authenticate')
        ->assertHasNoFormErrors();
    $this->assertAuthenticatedAs($user);
});

it('refuses a link that is not good, in the same words, and changes nothing', function (Closure $link) {
    Event::fake([PasswordReset::class]);
    $user = User::factory()->create();
    $password = $user->password;
    $token = $link($user);

    chooseNewPassword($user->refresh(), $token)
        ->assertNotified('This link can no longer be used')
        ->assertNoRedirect();

    expect($user->refresh()->password)->toBe($password);
    Event::assertNotDispatched(PasswordReset::class);
})->with([
    'a token that was never issued' => [fn (User $user) => 'not-a-token'],
    'a link that has expired' => [function (User $user) {
        $token = Password::broker()->createToken($user);
        test()->travel(61)->minutes();

        return $token;
    }],
    'an account deactivated since the link was sent' => [function (User $user) {
        $token = Password::broker()->createToken($user);
        $user->forceFill(['deactivated_at' => now()])->save();

        return $token;
    }],
    'an account that is still invited' => [function (User $user) {
        $token = Password::broker()->createToken($user);
        $user->forceFill(['invited_at' => now()])->save();

        return $token;
    }],
]);

it('asks again for a password it cannot take', function (string $password, string $confirmation) {
    $user = User::factory()->create();
    $token = Password::broker()->createToken($user);

    chooseNewPassword($user, $token, $password, $confirmation)->assertHasFormErrors(['password']);

    expect(Hash::check('password', $user->refresh()->password))->toBeTrue()
        ->and(Password::broker()->tokenExists($user, $token))->toBeTrue();
})->with([
    'one character short of twelve' => ['eleven-char', 'eleven-char'],
    'not repeated the same' => ['a brand new password', 'a different password'],
]);

it('saves a new password only for someone who could already sign in', function (Closure $user) {
    $user = $user();
    $password = $user->password;

    expect(fn () => app(ResetPasswordAction::class)->handle($user, 'a brand new password'))
        ->toThrow(InvariantViolationException::class, 'This account cannot choose a new password.');

    expect($user->refresh()->password)->toBe($password);
})->with([
    'a deactivated user' => [fn () => User::factory()->deactivated()->create()],
    'an invited user' => [fn () => User::factory()->invited()->create()],
]);
