<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Database\AppLoginService;
use App\Services\Demo\DemoMode;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\QueryException;

/**
 * Sets up the PostgreSQL login the running application connects as, from
 * `DB_APP_USERNAME` and `DB_APP_PASSWORD`. The `migrate` container runs it
 * after the migrations, as the owner of the database, so it is in place
 * before anything else starts. See `docs/self-hosting.md`.
 */
#[Signature('donoros:app-login')]
#[Description('Create or update the PostgreSQL login the running application connects as')]
final class AppLoginCommand extends Command
{
    private const string AS_OWNER = 'DonorOS connects to the database as its owner. Set DB_APP_USERNAME to give the running application a login of its own.';

    public function handle(AppLoginService $logins, Repository $config, DemoMode $demo): int
    {
        $login = trim((string) $config->get('donoros.database.app_login.username'));
        $password = (string) $config->get('donoros.database.app_login.password');

        if ($login === '') {
            $this->components->info(self::AS_OWNER);

            return self::SUCCESS;
        }

        $refusal = $logins->refusal($login);

        if ($refusal !== null) {
            $this->components->error($refusal);

            return self::FAILURE;
        }

        if ($logins->isOwner($login)) {
            $this->components->info(self::AS_OWNER);

            return self::SUCCESS;
        }

        if ($password === '') {
            $this->components->error("There is no password for {$login}. Set DB_APP_PASSWORD.");

            return self::FAILURE;
        }

        try {
            $logins->grant($login, $password, mayRebuild: $demo->isEnabled());
        } catch (QueryException $exception) {
            // The statement holds the password's verifier, so only the
            // database's own first line is shown.
            $reason = strtok((string) $exception->getPrevious()?->getMessage(), "\n");

            $this->components->error("{$login} could not be set up, and the database is as it was. It answered: ".($reason === false ? 'nothing' : trim($reason)));

            return self::FAILURE;
        }

        if ($demo->isEnabled()) {
            $this->components->info("The running application connects as {$login}, which may rebuild the database, because a demo resets itself.");

            return self::SUCCESS;
        }

        if ($logins->ownsTables($login)) {
            $this->components->warn("The running application connects as {$login}, which owns tables in this database and can still change them. That is so of a database a demo has rebuilt. Keep an organization's records in a database of their own.");

            return self::SUCCESS;
        }

        $this->components->info("The running application connects as {$login}, which reads and writes records and cannot change the database's rules.");

        return self::SUCCESS;
    }
}
