<?php

declare(strict_types=1);

namespace App\Services\Mcp;

use App\Models\OAuthSigningKey;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use phpseclib4\Crypt\RSA;
use RuntimeException;

/**
 * The key pair Passport signs and checks AI connections' tokens with.
 *
 * An operator may supply the pair as PASSPORT_PRIVATE_KEY and
 * PASSPORT_PUBLIC_KEY. Otherwise DonorOS generates one the first time it is
 * needed and keeps it in the database, the private key encrypted with the
 * application key. Every container then signs with the same key, a restart
 * signs nobody out, and one database dump remains a complete backup.
 *
 * `load()` puts the pair into Passport's configuration. It runs just before
 * Passport builds its servers, so a request that never touches OAuth never
 * reads it.
 */
final class OAuthKeyStore
{
    /**
     * The size of a generated key, as Passport's own `passport:keys` makes it.
     */
    public const int KEY_BITS = 4096;

    /**
     * Set in the configuration once the stored pair has been put there, so
     * that it is not taken for a pair the environment supplied.
     */
    private const string LOADED = 'passport.donoros_stored_key_loaded';

    public function __construct(
        private readonly Repository $config,
    ) {}

    /**
     * Whether the environment supplies the key pair.
     */
    public function suppliedByEnvironment(): bool
    {
        return ! $this->config->get(self::LOADED, false)
            && filled($this->config->get('passport.private_key'))
            && filled($this->config->get('passport.public_key'));
    }

    /**
     * Give Passport the key pair, generating it if there is none.
     */
    public function load(): void
    {
        if ($this->config->get(self::LOADED, false) || $this->suppliedByEnvironment()) {
            return;
        }

        $key = $this->stored() ?? $this->generate();

        $this->config->set([
            'passport.private_key' => $key->private_key,
            'passport.public_key' => $key->public_key,
            self::LOADED => true,
        ]);
    }

    /**
     * Take the stored pair out of Passport's configuration, so that the
     * next load reads it again, as a new process would.
     */
    public function forget(): void
    {
        if (! $this->config->get(self::LOADED, false)) {
            return;
        }

        $this->config->set(['passport.private_key' => null, 'passport.public_key' => null, self::LOADED => false]);
    }

    /**
     * The public key in use, for an operator to compare.
     */
    public function publicKey(): string
    {
        $this->load();

        return (string) $this->config->get('passport.public_key');
    }

    /**
     * A short fingerprint of the public key in use, for an operator to
     * compare between servers.
     */
    public function fingerprint(): string
    {
        $pem = $this->publicKey();
        $der = base64_decode((string) preg_replace('/-----[^-]+-----|\s+/', '', $pem), true);

        return rtrim(base64_encode(hash('sha256', $der === false ? $pem : $der, true)), '=');
    }

    /**
     * Replace the stored key pair with a new one. Every token signed with
     * the old key stops working. A refresh token is not signed with it, so
     * `donoros:oauth-keys --rotate` also revokes every connection.
     *
     * @throws RuntimeException When the environment supplies the key pair, which this cannot change.
     */
    public function rotate(): void
    {
        if ($this->suppliedByEnvironment()) {
            throw new RuntimeException('The signing key is set in PASSPORT_PRIVATE_KEY and PASSPORT_PUBLIC_KEY. Change it there.');
        }

        [$private, $public] = $this->newPair();

        DB::transaction(function () use ($private, $public): void {
            OAuthSigningKey::query()->whereKey(OAuthSigningKey::SINGLETON_ID)->delete();
            $this->insert($private, $public);
        });

        $this->config->set(['passport.private_key' => $private, 'passport.public_key' => $public, self::LOADED => true]);
    }

    private function stored(): ?OAuthSigningKey
    {
        return OAuthSigningKey::query()->find(OAuthSigningKey::SINGLETON_ID);
    }

    /**
     * Generate a pair and store it. Two containers that start at once may
     * both generate one: the first to store its pair wins, and the other
     * reads it back.
     */
    private function generate(): OAuthSigningKey
    {
        [$private, $public] = $this->newPair();

        $this->insert($private, $public);

        return $this->stored() ?? throw new RuntimeException('The OAuth signing key could not be stored.');
    }

    private function insert(string $private, string $public): void
    {
        $now = now();

        OAuthSigningKey::query()->insertOrIgnore([
            'id' => OAuthSigningKey::SINGLETON_ID,
            'private_key' => Crypt::encryptString($private),
            'public_key' => $public,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    /**
     * Generate a key pair with phpseclib, as Passport's own `passport:keys`
     * does. It carries its own OpenSSL settings, so a host whose settings
     * PHP cannot read still generates a key.
     *
     * @return array{string, string} The private key and the public key, PEM encoded.
     */
    private function newPair(): array
    {
        $key = RSA::createKey(self::KEY_BITS);

        return [(string) $key, (string) $key->getPublicKey()];
    }
}
