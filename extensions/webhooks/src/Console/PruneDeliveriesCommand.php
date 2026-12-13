<?php

declare(strict_types=1);

namespace DonorOS\Webhooks\Console;

use DonorOS\Webhooks\Actions\PruneDeliveriesAction;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Prunes the delivery log. The extension schedules it every day.
 */
#[Signature('webhooks:prune')]
#[Description('Drop Outbound Webhooks deliveries older than the delivery log keeps')]
final class PruneDeliveriesCommand extends Command
{
    public function handle(PruneDeliveriesAction $prune): int
    {
        $dropped = $prune->handle();

        $this->components->info($dropped === 1 ? '1 delivery was dropped.' : "{$dropped} deliveries were dropped.");

        return self::SUCCESS;
    }
}
