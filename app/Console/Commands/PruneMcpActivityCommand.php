<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\Mcp\PruneMcpActivityAction;
use App\Models\McpAuditLog;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Removes AI activity older than the audit log keeps it.
 */
#[Signature('donoros:mcp-prune-activity')]
#[Description('Remove AI activity older than a year from the audit log')]
final class PruneMcpActivityCommand extends Command
{
    public function handle(PruneMcpActivityAction $prune): int
    {
        $removed = $prune->handle();

        $this->components->info(sprintf(
            '%d %s older than %d days %s removed.',
            $removed,
            $removed === 1 ? 'entry' : 'entries',
            McpAuditLog::RETENTION_DAYS,
            $removed === 1 ? 'was' : 'were',
        ));

        return self::SUCCESS;
    }
}
