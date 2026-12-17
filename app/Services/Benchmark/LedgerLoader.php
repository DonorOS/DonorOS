<?php

declare(strict_types=1);

namespace App\Services\Benchmark;

use App\Enums\GiftStatus;
use App\Services\Benchmark\Writers\RowWriter;
use Illuminate\Database\Connection;

/**
 * Writes a chunk of the synthetic nonprofit in one transaction, in an order
 * in which every row a row refers to is already there.
 *
 * The ledger takes a gift only as a draft and posts it by update, once its
 * designations are in, so that is how the gifts arrive. No trigger is set
 * aside: on PostgreSQL every gift's designations are checked against its
 * amount as it is posted, as they are for a gift a person posts.
 */
final readonly class LedgerLoader
{
    public function __construct(
        private Connection $connection,
        private RowWriter $writer,
        private int $postedBy,
    ) {}

    /**
     * @param  array<string, list<array<int, int|string|bool|null>>>  $rows  By table, as `SyntheticNonprofit` gives them.
     */
    public function load(array $rows): void
    {
        $this->connection->transaction(function () use ($rows): void {
            foreach (SyntheticNonprofit::COLUMNS as $table => $columns) {
                $this->writer->write($table, $columns, $rows[$table] ?? []);

                if ($table === 'gift_designations') {
                    $this->post(array_column($rows['gifts'] ?? [], 0));
                }
            }
        });
    }

    /**
     * Post the chunk's gifts, each as of noon on its date.
     *
     * @param  array<int, int|string|bool|null>  $ids
     */
    private function post(array $ids): void
    {
        if ($ids === []) {
            return;
        }

        $postedAt = $this->connection->getDriverName() === 'pgsql'
            ? "(gift_date + time '12:00') at time zone 'UTC'"
            : "gift_date || ' 12:00:00'";

        $this->connection->table('gifts')
            ->whereBetween('id', [min($ids), max($ids)])
            ->where('status', GiftStatus::Draft->value)
            ->update([
                'status' => GiftStatus::Posted->value,
                'posted_by' => $this->postedBy,
                'posted_at' => $this->connection->raw($postedAt),
            ]);
    }
}
