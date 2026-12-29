<?php

declare(strict_types=1);

use App\Models\User;

it('turns two-step sign-in off for the person with the address', function () {
    $ada = User::factory()->withAuthenticatorApp()->withEmailCodes()->create(['name' => 'Ada Lovelace', 'email' => 'ada@example.org']);
    $grace = User::factory()->withAuthenticatorApp()->create();

    $this->artisan('donoros:two-step-off')
        ->expectsQuestion('Email', ' Ada@Example.org')
        ->expectsOutputToContain('Ada Lovelace now signs in with a password alone')
        ->assertSuccessful();

    expect($ada->refresh()->getAppAuthenticationSecret())->toBeNull()
        ->and($ada->hasEmailAuthentication())->toBeFalse()
        ->and($grace->refresh()->getAppAuthenticationSecret())->not->toBeNull();
});

it('says so when nobody has the address', function () {
    $this->artisan('donoros:two-step-off', ['--email' => 'nobody@example.org'])
        ->expectsOutputToContain('Nobody signs in with nobody@example.org.')
        ->assertFailed();
});
