<?php

declare(strict_types=1);

namespace App\Services\Reporting;

use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use InvalidArgumentException;

/**
 * The PostgreSQL login role a reporting tool connects as. It may read the
 * reporting views and nothing else, and it is held to a few connections and
 * to statements that end, so a report cannot crowd out the workspace.
 *
 * A role belongs to the database server, not to the database, so a backup
 * carries neither the role nor what it may read: set it up again after a
 * restore.
 */
final readonly class ReportingRoleService
{
    public const string DEFAULT_ROLE = 'donoros_reporting';

    /**
     * Connections the role may hold at once.
     */
    public const int CONNECTION_LIMIT = 5;

    /**
     * The minutes one statement may run before PostgreSQL stops it.
     */
    public const int STATEMENT_TIMEOUT_MINUTES = 2;

    /**
     * The minutes a transaction may sit open and idle before PostgreSQL ends
     * the connection, so that a forgotten one holds back no clean-up.
     */
    public const int IDLE_IN_TRANSACTION_TIMEOUT_MINUTES = 5;

    public const int MINIMUM_PASSWORD_LENGTH = 16;

    private const int SCRAM_ITERATIONS = 4096;

    public function __construct(
        private Connection $connection,
        private ReportingViews $views,
    ) {}

    /**
     * Why the role cannot be set up or removed here, or null when it can.
     * A role that holds more than a reporting role does is never touched.
     */
    public function refusal(string $role): ?string
    {
        if ($this->connection->getDriverName() !== 'pgsql') {
            return 'The reporting views and their role need PostgreSQL. This database is not PostgreSQL.';
        }

        if (preg_match('/^[a-z_][a-z0-9_]{0,62}$/', $role) !== 1 || str_starts_with($role, 'pg_')) {
            return "\"{$role}\" cannot name a reporting role. Use lower-case letters, digits, and underscores, and do not begin with pg_.";
        }

        if (! $this->views->exist()) {
            return 'This database has no reporting views yet. Run php artisan migrate, then try again.';
        }

        $existing = $this->connection->selectOne(<<<'SQL'
            select
                roles.rolname = current_user as is_current,
                roles.rolsuper or roles.rolcreaterole or roles.rolcreatedb or roles.rolreplication or roles.rolbypassrls as is_privileged,
                exists (select 1 from pg_class where relowner = roles.oid) as owns_relations,
                exists (select 1 from pg_auth_members where member = roles.oid) as has_memberships
            from pg_roles roles
            where roles.rolname = ?
            SQL, [$role]);

        if ($existing === null) {
            return null;
        }

        return match (true) {
            (bool) $existing->is_current => "{$role} is the role DonorOS itself connects as. Choose another name.",
            (bool) $existing->is_privileged, (bool) $existing->owns_relations, (bool) $existing->has_memberships => "{$role} is an existing role with more than a reporting role may have, so it was left as it is. Choose another name.",
            default => null,
        };
    }

    public function exists(string $role): bool
    {
        return $this->connection->table('pg_roles')->where('rolname', $role)->exists();
    }

    /**
     * Why a password will not do for the role, or null when it will. Only
     * printable ASCII is taken, so that the password reads the same to every
     * client that connects with it.
     */
    public function passwordProblem(string $password): ?string
    {
        if (strlen($password) < self::MINIMUM_PASSWORD_LENGTH) {
            return sprintf('Use at least %d characters.', self::MINIMUM_PASSWORD_LENGTH);
        }

        if (preg_match('/^[\x20-\x7E]+$/', $password) !== 1) {
            return 'Use letters, digits, spaces, and the punctuation on a US keyboard.';
        }

        return null;
    }

    /**
     * Creates the role, or brings an existing one back to what a reporting
     * role may do, in one transaction. A new role needs a password; null
     * keeps an existing role's. Without contacts, a role that could read
     * them no longer can.
     */
    public function grant(string $role, bool $withContacts, ?string $password): void
    {
        if ($password === null && ! $this->exists($role)) {
            throw new InvalidArgumentException("A new role needs a password, and none was given for {$role}.");
        }

        $verifier = $password === null ? null : $this->verifier($password, random_bytes(16));

        $this->connection->transaction(function () use ($role, $withContacts, $verifier): void {
            foreach ($this->grantStatements($role, $withContacts, $verifier) as $statement) {
                $this->connection->statement($statement);
            }
        });
    }

    /**
     * The statements `grant()` runs. Without a verifier they set no password:
     * that is for someone who manages the server's roles to run themselves,
     * then give the role a password of their own.
     *
     * @return list<string>
     */
    public function grantStatements(string $role, bool $withContacts, ?string $verifier = null): array
    {
        $name = $this->identifier($role);
        $password = $verifier === null ? '' : ' PASSWORD '.$this->literal($verifier);
        $views = $withContacts ? ReportingViews::VIEWS : array_values(array_diff(ReportingViews::VIEWS, ReportingViews::CONTACT_VIEWS));

        return [
            sprintf('%s ROLE %s LOGIN CONNECTION LIMIT %d%s', $this->exists($role) ? 'ALTER' : 'CREATE', $name, self::CONNECTION_LIMIT, $password),
            "ALTER ROLE {$name} SET default_transaction_read_only = on",
            sprintf("ALTER ROLE %s SET statement_timeout = '%dmin'", $name, self::STATEMENT_TIMEOUT_MINUTES),
            sprintf("ALTER ROLE %s SET idle_in_transaction_session_timeout = '%dmin'", $name, self::IDLE_IN_TRANSACTION_TIMEOUT_MINUTES),
            "REVOKE ALL ON ALL TABLES IN SCHEMA {$this->schema()} FROM {$name}",
            sprintf('GRANT SELECT ON %s TO %s', implode(', ', $views), $name),
        ];
    }

    /**
     * Takes away what the role may read in this database and removes it.
     * A role that still holds a privilege in another database of the same
     * server is kept, unable to read anything here.
     *
     * @return bool Whether the role was removed.
     */
    public function revoke(string $role): bool
    {
        return $this->connection->transaction(function () use ($role): bool {
            [$revoke, $drop] = $this->revokeStatements($role);

            $this->connection->statement($revoke);

            try {
                $this->connection->transaction(fn (): bool => $this->connection->statement($drop));
            } catch (QueryException $exception) {
                if ($exception->getCode() !== '2BP01') {
                    throw $exception;
                }

                return false;
            }

            return true;
        });
    }

    /**
     * @return array{0: string, 1: string}
     */
    public function revokeStatements(string $role): array
    {
        $name = $this->identifier($role);

        return [
            "REVOKE ALL ON ALL TABLES IN SCHEMA {$this->schema()} FROM {$name}",
            "DROP ROLE {$name}",
        ];
    }

    /**
     * The SCRAM-SHA-256 verifier PostgreSQL keeps for a password, worked out
     * here, so that the password itself never reaches the server or its log.
     */
    public function verifier(string $password, string $salt): string
    {
        $salted = hash_pbkdf2('sha256', $password, $salt, self::SCRAM_ITERATIONS, 32, true);
        $storedKey = hash('sha256', hash_hmac('sha256', 'Client Key', $salted, true), true);
        $serverKey = hash_hmac('sha256', 'Server Key', $salted, true);

        return sprintf(
            'SCRAM-SHA-256$%d:%s$%s:%s',
            self::SCRAM_ITERATIONS,
            base64_encode($salt),
            base64_encode($storedKey),
            base64_encode($serverKey),
        );
    }

    private function schema(): string
    {
        return $this->identifier((string) $this->connection->scalar('select current_schema()'));
    }

    private function identifier(string $name): string
    {
        return '"'.str_replace('"', '""', $name).'"';
    }

    private function literal(string $value): string
    {
        return "'".str_replace("'", "''", $value)."'";
    }
}
