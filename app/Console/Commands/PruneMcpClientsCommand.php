<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\Mcp\PruneMcpConnectionsAction;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Removes AI clients that registered themselves and went unused, and the
 * tokens and codes that expired or were revoked (RFC 003, section 5).
 */
#[Signature('donoros:mcp-prune-clients')]
#[Description('Remove unused AI clients and expired AI connection tokens')]
final class PruneMcpClientsCommand extends Command
{
    public function handle(PruneMcpConnectionsAction $prune): int
    {
        $removed = $prune->handle();

        $this->components->info(sprintf(
            '%d unused %s and %d expired or revoked %s were removed.',
            $removed['clients'],
            $removed['clients'] === 1 ? 'client' : 'clients',
            $removed['tokens'],
            $removed['tokens'] === 1 ? 'token' : 'tokens',
        ));

        return self::SUCCESS;
    }
}
