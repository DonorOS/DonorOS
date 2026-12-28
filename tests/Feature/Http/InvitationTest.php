<?php

declare(strict_types=1);

use App\Actions\Users\InviteUserAction;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Filament\Auth\Login;
use App\Models\User;
use App\Services\Users\InvitationLinkService;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;

/**
 * Someone who has been invited, with the link they were sent.
 *
 * @return array{User, string}
 */
function invitation(): array
{
    $user = User::factory()->invited()->role(UserRole::Finance)->create(['name' => 'Grace Hopper', 'email' => 'grace@example.org']);

    return [$user, app(InvitationLinkService::class)->for($user)];
}

beforeEach(function () {
    $this->travelTo('2026-12-12 10:00:00');
    organizationReadyForReceipts();
    Mail::fake();
});

it('welcomes an invited user by name and asks for a password', function () {
    [, $link] = invitation();

    $this->get($link)
        ->assertOk()
        ->assertSeeInOrder(['Welcome, Grace Hopper', 'Riverbend Community Fund', 'as Finance', 'grace@example.org', 'Save and sign in'])
        ->assertDontSee('fi-sidebar');
});

it('sets the password, signs the user in, and closes the link', function () {
    [$grace, $link] = invitation();

    $this->post($link, ['password' => 'a-long-password', 'password_confirmation' => 'a-long-password'])->assertRedirect('/');

    $this->assertAuthenticatedAs($grace);
    expect($grace->refresh())
        ->status()->toBe(UserStatus::Active)
        ->and(Hash::check('a-long-password', $grace->password))->toBeTrue();

    auth()->logout();

    $this->get($link)->assertForbidden()->assertSee('This invitation is closed');
    $this->post($link, ['password' => 'another-password', 'password_confirmation' => 'another-password'])->assertForbidden();
    expect(Hash::check('a-long-password', $grace->refresh()->password))->toBeTrue();
});

it('asks again for a password it cannot take', function (array $input, string $message) {
    [$grace, $link] = invitation();

    $this->from($link)->post($link, $input)->assertRedirect($link)->assertSessionHasErrors(['password' => $message]);

    $this->assertGuest();
    expect($grace->refresh()->status())->toBe(UserStatus::Invited);
})->with([
    'none' => [[], 'The password field is required.'],
    'one character short of twelve' => [['password' => 'eleven-char', 'password_confirmation' => 'eleven-char'], 'The password field must be at least 12 characters.'],
    'not repeated the same' => [['password' => 'a-long-password', 'password_confirmation' => 'a-long-passwork'], 'The two passwords do not match.'],
]);

it('shows a closed invitation and nothing else for a link that is not good', function (Closure $link) {
    [$grace, $good] = invitation();
    $link = $link($grace, $good);

    $this->get($link)->assertForbidden()->assertSee('This invitation is closed')->assertDontSee('Grace Hopper');
    $this->post($link, ['password' => 'a-long-password', 'password_confirmation' => 'a-long-password'])->assertForbidden();

    $this->assertGuest();
    expect(Hash::check('a-long-password', $grace->refresh()->password))->toBeFalse();
})->with([
    'unsigned' => [fn (User $grace) => "/invitation/{$grace->id}"],
    'signed for someone else' => [fn (User $grace, string $good) => str_replace("/invitation/{$grace->id}", '/invitation/'.User::factory()->invited()->create()->id, $good)],
    'expired' => [function (User $grace, string $good) {
        test()->travelTo('2026-12-19 10:00:01');

        return $good;
    }],
    'sent again since' => [function (User $grace, string $good) {
        test()->travelTo('2026-12-12 11:00:00');
        app(InviteUserAction::class)->resend($grace);

        return $good;
    }],
    'for someone since deactivated' => [function (User $grace, string $good) {
        $grace->forceFill(['deactivated_at' => now()])->save();

        return $good;
    }],
]);

it('answers an invitation for nobody as not found', function () {
    $this->get('/invitation/999')->assertNotFound();
});

/*
 * Signing in, as the roles and statuses change it.
 */

it('notes when a user last signed in', function () {
    $user = User::factory()->create();

    Livewire::test(Login::class)->fillForm(['email' => $user->email, 'password' => 'password'])->call('authenticate');

    expect($user->refresh()->last_login_at?->toDateTimeString())->toBe('2026-12-12 10:00:00');
});

it('does not sign in someone who may not use the workspace', function (Closure $user) {
    $user = $user();

    Livewire::test(Login::class)
        ->fillForm(['email' => $user->email, 'password' => 'password'])
        ->call('authenticate')
        ->assertHasFormErrors(['email']);

    $this->assertGuest();
})->with([
    'deactivated' => [fn () => User::factory()->deactivated()->create()],
    'invited, with a password nobody knows' => [fn () => User::factory()->invited()->create()],
]);

it('signs out a user who is deactivated while signed in', function () {
    $user = User::factory()->create();
    $this->actingAs($user)->get('/')->assertOk();

    $user->forceFill(['deactivated_at' => now()])->save();

    $this->get('/')->assertRedirect('/login');
    $this->assertGuest();
});
