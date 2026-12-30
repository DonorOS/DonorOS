<?php

declare(strict_types=1);

namespace App\Services\Export;

use Generator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\PostgresConnection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use stdClass;

/**
 * Reads every record of a query once, in the query's own order, for an
 * export of any length.
 *
 * Reading in chunks runs the whole query again for each chunk. A view that
 * works out every donor's giving before it can choose its rows then takes
 * as long for each two hundred rows as its page takes to open. Here the
 * query runs once. On PostgreSQL it is opened as a cursor on the server,
 * because the driver would otherwise hold every row in memory before the
 * first is read. Elsewhere the driver hands rows over as it reads them.
 *
 * Records are built a slice at a time, with the relations the query asks
 * for loaded for the slice, so memory holds one slice however long the
 * export is.
 */
final class RecordReader
{
    public const int SLICE = 500;

    private static int $opened = 0;

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return Generator<int, TModel>
     */
    public function read(Builder $query, int $slice = self::SLICE): Generator
    {
        $scoped = $query->applyScopes();

        foreach ($this->slices($scoped->getQuery(), max(1, $slice)) as $rows) {
            $records = $scoped->hydrate($rows)->all();
            $records = $scoped->applyAfterQueryCallbacks(
                $scoped->getModel()->newCollection($scoped->eagerLoadRelations($records)),
            );

            foreach ($records as $record) {
                yield $record;
            }
        }
    }

    /**
     * The rows of a query, a slice at a time, from one run of it.
     *
     * @return Generator<int, list<stdClass>>
     */
    private function slices(QueryBuilder $query, int $slice): Generator
    {
        if ($query->getConnection() instanceof PostgresConnection) {
            yield from $this->slicesFromCursor($query, $slice);

            return;
        }

        $rows = [];

        foreach ($query->cursor() as $row) {
            $rows[] = $row;

            if (count($rows) === $slice) {
                yield $rows;

                $rows = [];
            }
        }

        if ($rows !== []) {
            yield $rows;
        }
    }

    /**
     * A cursor lives inside a transaction, which is rolled back if the
     * reader is let go before the last row, as when a download is stopped.
     *
     * @return Generator<int, list<stdClass>>
     */
    private function slicesFromCursor(QueryBuilder $query, int $slice): Generator
    {
        $connection = $query->getConnection();
        $cursor = 'donoros_read_'.(++self::$opened);
        $level = $connection->transactionLevel();

        $connection->beginTransaction();

        try {
            // The planner otherwise favours a plan that finds the first rows
            // soon over the one that finds them all soonest.
            $connection->statement('set local cursor_tuple_fraction = 1');
            $connection->statement("declare {$cursor} no scroll cursor for ".$query->toSql(), $query->getBindings());

            do {
                /** @var list<stdClass> $rows */
                $rows = $connection->select("fetch forward {$slice} from {$cursor}");

                if ($rows !== []) {
                    yield $rows;
                }
            } while (count($rows) === $slice);

            $connection->statement("close {$cursor}");
            $connection->commit();
        } finally {
            if ($connection->transactionLevel() > $level) {
                $connection->rollBack();
            }
        }
    }
}
