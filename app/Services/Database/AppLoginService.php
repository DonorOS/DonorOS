<?php

declare(strict_types=1);

namespace App\Services\Database;

use App\Services\Reporting\ReportingRoleService;
use Illuminate\Database\Connection;
use RuntimeException;

/**
 * The PostgreSQL login the running application connects as, apart from the
 * one that owns the database and applies migrations.
 *
 * It reads and writes rows, and can do nothing to the database's own
 * rules: it cannot drop or disable the ledger's triggers, alter or empty a
 * table, create anything, or read a file on the server. So what the
 * triggers refuse stays refused even to someone who has found a way to run
 * SQL as the application.
 *
 * A login belongs to the database server, not to the database, so a backup
 * carries neither the login nor what it may do. The `migrate` container
 * sets both up again each time it runs.
 */
final readonly class AppLoginService
{
    private const string ROWS = 'SELECT, INSERT, UPDATE, DELETE';

    public function __construct(
        private Connection $connection,
        private ReportingRoleService $passwords,
    ) {}

    /**
     * Why the login cannot be set up here, or null when it can. A login
     * that holds a privilege of the server is never touched.
     */
    public function refusal(string $login): ?string
    {
        if ($this->connection->getDriverName() !== 'pgsql') {
            return 'A separate login for the application needs PostgreSQL. This database is not PostgreSQL.';
        }

        if (preg_match('/^[a-z_][a-z0-9_]{0,62}$/', $login) !== 1 || str_starts_with($login, 'pg_')) {
            return "\"{$login}\" cannot name a login. Use lower-case letters, digits, and underscores, and do not begin with pg_.";
        }

        if ($this->isOwner($login)) {
            return null;
        }

        $isPrivileged = $this->connection->scalar(<<<'SQL'
            select rolsuper or rolcreaterole or rolcreatedb or rolreplication or rolbypassrls
            from pg_roles
            where rolname = ?
            SQL, [$login]);

        return $isPrivileged === true
            ? "{$login} is an existing login with privileges over the whole server, so it was left as it is. Choose another name."
            : null;
    }

    /**
     * Whether the login is the one this connection is made as: the owner,
     * which needs nothing set up.
     */
    public function isOwner(string $login): bool
    {
        return $this->connection->scalar('select current_user') === $login;
    }

    /**
     * Whether the login owns a table here, as it does in a database that
     * a demo has rebuilt. What it owns it can alter, whatever it is granted.
     */
    public function ownsTables(string $login): bool
    {
        return $this->connection->table('pg_tables')
            ->whereRaw('schemaname = current_schema()')
            ->where('tableowner', $login)
            ->exists();
    }

    /**
     * Creates the login, or brings an existing one back to what it may do,
     * in one transaction.
     *
     * A demo erases and rebuilds its own database, which only an owner can
     * do, so there the login is made a member of the owner. A demo holds
     * sample records only.
     *
     * @throws RuntimeException when `refusal()` gives a reason.
     */
    public function grant(string $login, string $password, bool $mayRebuild = false): void
    {
        $refusal = $this->refusal($login);

        if ($refusal !== null) {
            throw new RuntimeException($refusal);
        }

        $verifier = $this->passwords->verifier($password, random_bytes(16));

        $this->connection->transaction(function () use ($login, $verifier, $mayRebuild): void {
            foreach ($this->grantStatements($login, $verifier, $mayRebuild) as $statement) {
                $this->connection->statement($statement);
            }
        });
    }

    /**
     * @return list<string>
     */
    public function grantStatements(string $login, string $verifier, bool $mayRebuild = false): array
    {
        $name = $this->identifier($login);
        $owner = $this->identifier((string) $this->connection->scalar('select current_user'));
        $database = $this->identifier((string) $this->connection->scalar('select current_database()'));
        $schema = $this->identifier((string) $this->connection->scalar('select current_schema()'));
        $exists = $this->connection->table('pg_roles')->where('rolname', $login)->exists();
        $isMember = $exists && $this->connection->scalar("select pg_has_role(?, current_user, 'member')", [$login]) === true;

        return [
            // A login that exists holds no privilege of the server, or
            // `refusal()` would have left it alone, and only a superuser
            // may name those attributes on a role that exists.
            sprintf(
                $exists ? 'ALTER ROLE %s LOGIN PASSWORD %s' : 'CREATE ROLE %s LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION NOBYPASSRLS PASSWORD %s',
                $name,
                "'".str_replace("'", "''", $verifier)."'",
            ),
            // Only a superuser may change who belongs to the owner, so an
            // owner that is not one is asked for nothing that already holds.
            ...match (true) {
                $mayRebuild && ! $isMember => ["GRANT {$owner} TO {$name}"],
                ! $mayRebuild && $isMember => ["REVOKE {$owner} FROM {$name}"],
                default => [],
            },
            "GRANT CONNECT ON DATABASE {$database} TO {$name}",
            "GRANT USAGE ON SCHEMA {$schema} TO {$name}",
            "REVOKE ALL ON ALL TABLES IN SCHEMA {$schema} FROM {$name}",
            sprintf('GRANT %s ON ALL TABLES IN SCHEMA %s TO %s', self::ROWS, $schema, $name),
            "GRANT USAGE, SELECT ON ALL SEQUENCES IN SCHEMA {$schema} TO {$name}",
            sprintf('ALTER DEFAULT PRIVILEGES FOR ROLE %s IN SCHEMA %s GRANT %s ON TABLES TO %s', $owner, $schema, self::ROWS, $name),
            "ALTER DEFAULT PRIVILEGES FOR ROLE {$owner} IN SCHEMA {$schema} GRANT USAGE, SELECT ON SEQUENCES TO {$name}",
        ];
    }

    private function identifier(string $name): string
    {
        return '"'.str_replace('"', '""', $name).'"';
    }
}
