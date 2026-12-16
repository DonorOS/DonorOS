<?php

declare(strict_types=1);

namespace App\Actions\Imports;

use App\Contracts\Imports\Data\SourcePage;
use App\Enums\ImportRunStatus;
use App\Exceptions\ImportSourceUnavailableException;
use App\Exceptions\InvariantViolationException;
use App\Jobs\CheckImportRun;
use App\Jobs\StageImportRun;
use App\Models\ImportRun;
use App\Models\ImportRunRow;
use App\Services\Imports\ImportSourceManager;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Reads a run's rows from its source, a page at a time. A page's rows and
 * the cursor for the page after it are saved in one transaction, so that
 * reading stops and is carried on without a row being staged twice or left
 * out. The only tables written are the import's own.
 */
final class StageImportRunAction
{
    private const int ROWS_PER_INSERT = 500;

    public function __construct(
        private readonly ImportSourceManager $sources,
    ) {}

    /**
     * Read the next page and stage its rows. After the last page the run
     * goes on to its check.
     *
     * @throws ImportSourceUnavailableException When the source cannot be read just now. The reason is kept with the run first.
     */
    public function handle(ImportRun $run): ImportRun
    {
        $run = ImportRun::query()->whereKey($run->getKey())->firstOrFail();

        if ($run->status !== ImportRunStatus::Staging) {
            return $run;
        }

        $source = $this->sources->find($run->source);

        if ($source === null) {
            return $this->stop($run, 'The extension that reads from this source is not installed or not enabled. Enable it, and carry on.');
        }

        $cursor = $run->source_cursor;
        $staged = $run->row_count;

        try {
            $page = $source->page($run->type, $cursor);
        } catch (ImportSourceUnavailableException $exception) {
            $this->stop($run, $exception->getMessage());

            throw $exception;
        }

        if ($page->next !== null && $page->next == $cursor) {
            throw new LogicException("The source [{$run->source}] gave the cursor it was asked with as the next one, so it would never reach its last page.");
        }

        $rows = $this->cells($run, $page);

        $run = DB::transaction(function () use ($run, $page, $rows, $cursor, $staged): ImportRun {
            $run = ImportRun::query()->whereKey($run->getKey())->lockForUpdate()->firstOrFail();

            // Another worker has staged this page, or the run was discarded while the source was asked.
            if ($run->status !== ImportRunStatus::Staging || $run->row_count !== $staged || $run->source_cursor != $cursor) {
                return $run;
            }

            foreach (array_chunk($rows, self::ROWS_PER_INSERT) as $offset => $chunk) {
                ImportRunRow::query()->insert(array_map(fn (array $cells, int $index): array => [
                    'import_run_id' => $run->id,
                    'row_number' => $staged + $offset * self::ROWS_PER_INSERT + $index + 1,
                    'cells' => json_encode($cells, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                    'status' => 'pending',
                ], $chunk, array_keys($chunk)));
            }

            $isLast = $page->next === null;

            $run->forceFill([
                'row_count' => $staged + count($rows),
                'source_cursor' => $page->next,
                'options' => [...$run->options, ...($page->total === null ? [] : ['source_total' => $page->total])],
                'failure_reason' => null,
                ...($isLast ? ['status' => ImportRunStatus::Checking, 'staged_at' => now(), 'processed_count' => 0] : []),
            ])->save();

            return $run;
        });

        if ($run->status === ImportRunStatus::Checking && $run->checked_at === null) {
            CheckImportRun::dispatch($run)->afterCommit();
        }

        return $run;
    }

    /**
     * Keep the reason reading stopped. The run stays where it stands, to
     * be carried on from its cursor.
     */
    public function stop(ImportRun $run, string $reason): ImportRun
    {
        return DB::transaction(function () use ($run, $reason): ImportRun {
            $run = ImportRun::query()->whereKey($run->getKey())->lockForUpdate()->firstOrFail();

            if ($run->status === ImportRunStatus::Staging) {
                $run->forceFill(['failure_reason' => $reason])->save();
            }

            return $run;
        });
    }

    /**
     * Carry on reading a run that stopped.
     *
     * @throws InvariantViolationException
     */
    public function resume(ImportRun $run): ImportRun
    {
        $run = DB::transaction(function () use ($run): ImportRun {
            $run = ImportRun::query()->whereKey($run->getKey())->lockForUpdate()->firstOrFail();

            if ($run->status !== ImportRunStatus::Staging || ! $run->hasStopped()) {
                throw new InvariantViolationException('This import is not waiting to be read.');
            }

            $run->forceFill(['failure_reason' => null])->save();

            return $run;
        });

        StageImportRun::dispatch($run)->afterCommit();

        return $run;
    }

    /**
     * Each row of a page as the cells of the run's columns, in order.
     *
     * A value is text. A whole number is taken as its digits, since an
     * identifier is often one. Anything else is a mistake in the source: a
     * float most of all, which cannot hold an amount.
     *
     * @return list<list<string>>
     */
    private function cells(ImportRun $run, SourcePage $page): array
    {
        $rows = [];

        foreach ($page->rows as $row) {
            $cells = [];

            foreach ($run->headers as $field) {
                $value = $row[$field] ?? '';

                // What a source hands over is checked here, whatever its own types promise.
                if (! is_string($value) && ! is_int($value)) {
                    throw new LogicException("The source [{$run->source}] gave [{$field}] as ".get_debug_type($value).'. A source gives every value as text.');
                }

                $cells[] = trim((string) $value);
            }

            $rows[] = $cells;
        }

        return $rows;
    }
}
