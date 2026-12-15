<?php

declare(strict_types=1);

namespace Tests\Fixtures\Extensions;

use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

/**
 * Records the table of every statement that writes while some work is
 * done: a row inserted, changed, or removed, and a table created, altered,
 * or dropped.
 *
 * An extension's tests use it, through `expectWritesOnlyTo()`, to prove
 * that it writes to no table but its own (RFC 002, section 2).
 */
final class RecordsWrites
{
    private const string WRITE = '/^\s*(?:insert(?:\s+or\s+\w+)?\s+into|update|delete\s+from|truncate(?:\s+table)?|alter\s+table|create\s+table(?:\s+if\s+not\s+exists)?|drop\s+table(?:\s+if\s+exists)?)\s+["`]?(\w+)/i';

    /**
     * The table of each statement that wrote during the work, in order,
     * and once for each statement.
     *
     * @return list<string>
     */
    public static function during(Closure $work): array
    {
        $written = [];
        $recording = true;

        DB::listen(function (QueryExecuted $query) use (&$written, &$recording): void {
            if ($recording && preg_match(self::WRITE, $query->sql, $match) === 1) {
                $written[] = $match[1];
            }
        });

        try {
            $work();
        } finally {
            $recording = false;
        }

        return $written;
    }
}
