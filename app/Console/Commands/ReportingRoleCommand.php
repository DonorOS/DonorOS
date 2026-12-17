<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Reporting\ReportingRoleService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;

use function Laravel\Prompts\password;

/**
 * Sets up the PostgreSQL role a reporting tool connects as. See
 * `docs/reporting.md`.
 */
#[Signature('donoros:reporting-role
    {role=donoros_reporting : The name the reporting tool signs in to PostgreSQL with}
    {--with-contacts : Also let it read names, email addresses, phone numbers, and mailing addresses}
    {--revoke : Take away what it may read here, and remove it}
    {--sql : Print the statements for the owner of the database to run, and change nothing}')]
#[Description('Create or update the read-only PostgreSQL role that reporting tools connect as')]
final class ReportingRoleCommand extends Command
{
    public function handle(ReportingRoleService $roles): int
    {
        $role = (string) $this->argument('role');
        $refusal = $roles->refusal($role);

        if ($refusal !== null) {
            $this->components->error($refusal);

            return self::FAILURE;
        }

        if ($this->option('revoke')) {
            return $this->revoke($roles, $role);
        }

        $withContacts = (bool) $this->option('with-contacts');

        if ($this->option('sql')) {
            $this->line('-- Run these as the owner of the DonorOS database.');

            foreach ($roles->grantStatements($role, $withContacts) as $statement) {
                $this->line("{$statement};");
            }

            if (! $roles->exists($role)) {
                $this->line("-- Then give the role a password in psql, which sends the server only its SCRAM verifier: \\password {$role}");
            }

            return self::SUCCESS;
        }

        $exists = $roles->exists($role);
        $password = password(
            label: $exists ? "New password for {$role}" : "Password for {$role}",
            required: $exists ? false : 'A new role needs a password.',
            validate: fn (string $value): ?string => $value === '' ? null : $roles->passwordProblem($value),
            hint: $exists ? 'Leave it empty to keep the password it has.' : sprintf('At least %d characters.', ReportingRoleService::MINIMUM_PASSWORD_LENGTH),
        );

        try {
            $roles->grant($role, $withContacts, $password === '' ? null : $password);
        } catch (QueryException $exception) {
            if ($exception->getCode() !== '42501') {
                throw $exception;
            }

            $this->components->error('The database user DonorOS connects as may not manage roles here. Run the command again with --sql, and ask the owner of the database to run what it prints.');

            return self::FAILURE;
        }

        $this->components->info($withContacts
            ? "{$role} can now read the reporting views, with names and contact details."
            : "{$role} can now read the reporting views, without names or contact details.");
        $this->components->bulletList([
            'It reads only, and changes nothing.',
            sprintf('It holds at most %d connections, and a statement stops after %d minutes.', ReportingRoleService::CONNECTION_LIMIT, ReportingRoleService::STATEMENT_TIMEOUT_MINUTES),
            'Run this again after a restore: a backup keeps the views, but not the role.',
            'docs/reporting.md shows how a reporting tool reaches the database.',
        ]);

        return self::SUCCESS;
    }

    private function revoke(ReportingRoleService $roles, string $role): int
    {
        if (! $roles->exists($role)) {
            $this->components->info("There is no role named {$role}. Nothing was changed.");

            return self::SUCCESS;
        }

        if ($this->option('sql')) {
            $this->line('-- Run these as the owner of the DonorOS database.');

            foreach ($roles->revokeStatements($role) as $statement) {
                $this->line("{$statement};");
            }

            return self::SUCCESS;
        }

        if ($roles->revoke($role)) {
            $this->components->info("{$role} was removed.");
        } else {
            $this->components->warn("{$role} can no longer read anything here. It still holds privileges in another database on this server, so it was kept.");
        }

        return self::SUCCESS;
    }
}
