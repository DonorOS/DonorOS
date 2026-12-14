<?php

declare(strict_types=1);

use App\Models\OAuthSigningKey;
use App\Services\Mcp\OAuthKeyStore;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use League\OAuth2\Server\ResourceServer;

/*
 * Passport signs AI connections' tokens with a key pair. Unless the
 * environment supplies one, DonorOS makes its own on first use and keeps it
 * in the database, so every container signs alike and a backup holds it.
 */

beforeEach(function (): void {
    config(['passport.private_key' => null, 'passport.public_key' => null]);
});

it('makes a key pair on first use, keeps it encrypted, and uses it from then on', function (): void {
    expect(OAuthSigningKey::query()->count())->toBe(0);

    app(ResourceServer::class);

    $row = DB::table('oauth_signing_keys')->sole();

    expect($row->id)->toBe(OAuthSigningKey::SINGLETON_ID)
        ->and($row->private_key)->not->toContain('PRIVATE KEY')
        ->and(Crypt::decryptString($row->private_key))->toContain('-----BEGIN PRIVATE KEY-----')
        ->and($row->public_key)->toContain('-----BEGIN PUBLIC KEY-----')
        ->and(config('passport.public_key'))->toBe($row->public_key);

    $keys = app(OAuthKeyStore::class);
    $keys->forget();
    $keys->load();

    expect(OAuthSigningKey::query()->count())->toBe(1)
        ->and(config('passport.public_key'))->toBe($row->public_key);
});

it('uses the key pair the environment supplies, and stores nothing', function (): void {
    config(['passport.private_key' => 'private', 'passport.public_key' => 'public']);

    app(OAuthKeyStore::class)->load();

    expect(OAuthSigningKey::query()->count())->toBe(0)
        ->and(config('passport.private_key'))->toBe('private');
});

it('replaces the stored key pair when asked', function (): void {
    $keys = app(OAuthKeyStore::class);
    $before = $keys->fingerprint();

    $this->artisan('donoros:oauth-keys', ['--rotate' => true, '--force' => true])
        ->expectsOutputToContain('A new key pair is in use')
        ->assertSuccessful();

    expect(OAuthSigningKey::query()->count())->toBe(1)
        ->and($keys->fingerprint())->not->toBe($before);
});

it('refuses to replace a key pair the environment supplies', function (): void {
    config(['passport.private_key' => 'private', 'passport.public_key' => 'public']);

    $this->artisan('donoros:oauth-keys', ['--rotate' => true, '--force' => true])
        ->expectsOutputToContain('PASSPORT_PRIVATE_KEY')
        ->assertFailed();
});
