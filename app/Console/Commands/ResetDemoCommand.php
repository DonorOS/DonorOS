<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\DemoAccount;
use App\Models\User;
use App\Services\Demo\DemoMode;
use Database\Seeders\DemoNonprofitSeeder;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

/**
 * Puts a public demo back as it began: erases the database, migrates it,
 * seeds the demo nonprofit, and clears the cache.
 *
 * It erases everything, so it runs only where that is meant. Demo mode
 * must be on, and the database must be empty or already hold the demo's
 * own accounts. An installation with accounts of its own is refused, even
 * with demo mode turned on by mistake.
 *
 * What the seeding queues is done here, as it is queued. Nothing of it is
 * left for a worker to do later, against the demo as visitors find it.
 */
#[Signature('donoros:demo-reset {--force : Reset without asking}')]
#[Description('Erase a public demo and seed its sample data again. Runs only in demo mode')]
final class ResetDemoCommand extends Command
{
    public function handle(DemoMode $demo): int
    {
        if (! $demo->isEnabled()) {
            $this->components->error('Demo mode is off, so nothing was changed. This command erases the database, and runs only where DONOROS_DEMO_MODE is true.');

            return self::FAILURE;
        }

        if ($this->holdsAnotherInstallation()) {
            $this->components->error('This database holds accounts that are not the demo\'s, so nothing was changed. A demo is reset only on a database of its own.');

            return self::FAILURE;
        }

        if (! $this->option('force') && ! $this->confirm('This erases every record in the database and seeds the demo again. Continue?')) {
            $this->components->warn('Nothing was changed.');

            return self::FAILURE;
        }

        config(['queue.default' => 'sync']);

        $this->call('migrate:fresh', ['--force' => true]);
        $this->call('db:seed', ['--class' => DemoNonprofitSeeder::class, '--force' => true]);
        $this->call('cache:clear');

        $this->components->info('The demo was reset.');

        return self::SUCCESS;
    }

    /**
     * Whether the database has accounts and they are not a demo's: any of
     * the demo accounts is missing. An empty database is a demo about to
     * be seeded.
     */
    private function holdsAnotherInstallation(): bool
    {
        if (! Schema::hasTable('users') || User::query()->doesntExist()) {
            return false;
        }

        $emails = array_map(fn (DemoAccount $account): string => $account->email(), DemoAccount::cases());

        return User::query()->whereIn('email', $emails)->count() !== count($emails);
    }
}
