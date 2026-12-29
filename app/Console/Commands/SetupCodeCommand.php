<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Setup\SetupCode;
use App\Services\Setup\SetupService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Shows the code first-run setup asks for. Only someone who can run a
 * command on the server can read it, which is the point.
 */
#[Signature('donoros:setup-code')]
#[Description('Show the code that first-run setup asks for')]
final class SetupCodeCommand extends Command
{
    public function handle(SetupService $setup, SetupCode $code): int
    {
        if (! $setup->isNeeded()) {
            $this->components->info('DonorOS is already set up, so no code is needed. Sign in at its address.');

            return self::SUCCESS;
        }

        $this->components->info('Setup code: '.$code->current());
        $this->line('  Open DonorOS in your browser and enter it on the first step of setup.');

        return self::SUCCESS;
    }
}
