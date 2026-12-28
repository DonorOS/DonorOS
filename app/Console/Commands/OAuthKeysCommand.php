<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\Mcp\RevokeMcpAccessAction;
use App\Exceptions\InvariantViolationException;
use App\Services\Mcp\OAuthKeyStore;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use RuntimeException;

/**
 * Shows which key signs AI connections' tokens, or replaces it.
 *
 * The key pair is generated on first use and kept in the database, unless
 * PASSPORT_PRIVATE_KEY and PASSPORT_PUBLIC_KEY supply it. Replacing it
 * signs out every AI connection, which must then be approved again.
 */
#[Signature('donoros:oauth-keys {--rotate : Replace the stored key pair, which signs out every AI connection} {--force : Rotate without asking}')]
#[Description('Show the key that signs AI connection tokens, or replace it')]
final class OAuthKeysCommand extends Command
{
    public function handle(OAuthKeyStore $keys, RevokeMcpAccessAction $revoke): int
    {
        if ($this->option('rotate')) {
            if (! $this->option('force') && ! $this->confirm('Every AI connection will be signed out and must be approved again. Replace the key?')) {
                $this->components->info('The key was not replaced.');

                return self::SUCCESS;
            }

            try {
                $keys->rotate();
            } catch (RuntimeException $exception) {
                $this->components->error($exception->getMessage());

                return self::FAILURE;
            }

            // A token signed with the old key no longer works, but a
            // connection could renew itself with its refresh token, which
            // the key does not sign. Revoking each closes that way back in.
            try {
                $revoke->everyone();
            } catch (InvariantViolationException $exception) {
                $this->components->warn($exception->getMessage());
            }

            $this->components->info('A new key pair is in use. Every AI connection must be approved again.');
        }

        $this->components->twoColumnDetail('Kept in', $keys->suppliedByEnvironment() ? 'PASSPORT_PRIVATE_KEY and PASSPORT_PUBLIC_KEY' : 'The database, encrypted with APP_KEY');
        $this->components->twoColumnDetail('Public key fingerprint', 'SHA256:'.$keys->fingerprint());

        return self::SUCCESS;
    }
}
