<?php

declare(strict_types=1);

namespace App\Listeners;

use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Foundation\Events\DiagnosingHealth;
use RuntimeException;
use Throwable;

/**
 * Makes the health check at /up answer for the database as well as the
 * application, so that a container is healthy only while it can reach it.
 */
final class CheckDatabaseHealth
{
    public function __construct(
        private readonly ConnectionResolverInterface $database,
    ) {}

    /**
     * @throws RuntimeException When the database does not answer. The message names no host or account.
     */
    public function handle(DiagnosingHealth $event): void
    {
        try {
            $this->database->connection()->select('select 1');
        } catch (Throwable $exception) {
            throw new RuntimeException('The database cannot be reached.', previous: $exception);
        }
    }
}
