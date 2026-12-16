<?php

declare(strict_types=1);

namespace DonorOS\AuthorizeNet\Console;

use DonorOS\AuthorizeNet\Actions\PruneCheckoutsAction;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Prunes checkouts that were never paid. The extension schedules it every
 * day.
 */
#[Signature('authorize-net:prune')]
#[Description('Drop Authorize.net checkouts that were never paid, with the donor details they hold')]
final class PruneCheckoutsCommand extends Command
{
    public function handle(PruneCheckoutsAction $prune): int
    {
        $dropped = $prune->handle();

        $this->components->info($dropped === 1 ? '1 checkout was dropped.' : "{$dropped} checkouts were dropped.");

        return self::SUCCESS;
    }
}
