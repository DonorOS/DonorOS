<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Models\ImportRun;
use App\Models\ImportRunRowKey;

/**
 * The rows a run's check has passed, by what makes each the same as
 * another: a legacy identifier, an email address with a name, a fund's
 * name. A later row finds an earlier one through an index, so the rows
 * between are never read again, however long the run is.
 *
 * A key is kept with the first row it was seen on. A row that is checked a
 * second time, after a job was lost, finds its own keys and is not taken
 * for a copy of itself.
 */
final class ImportRowKeys
{
    /**
     * The earliest row before this one that has one of the keys. The keys
     * are tried in the order given, and the first that an earlier row has
     * decides.
     */
    public function earlierRow(ImportRun $run, int $rowNumber, string ...$keys): ?int
    {
        if ($keys === []) {
            return null;
        }

        $hashes = array_map($this->hash(...), $keys);

        $rows = ImportRunRowKey::query()
            ->where('import_run_id', $run->id)
            ->whereIn('key', $hashes)
            ->where('row_number', '<', $rowNumber)
            ->pluck('row_number', 'key');

        foreach ($hashes as $hash) {
            if (isset($rows[$hash])) {
                return (int) $rows[$hash];
            }
        }

        return null;
    }

    /**
     * The earlier row that has each of the keys, for the keys that one
     * has, in the order the keys are given.
     *
     * @return array<string, int> The row's number, by its key.
     */
    public function earlierRows(ImportRun $run, int $rowNumber, string ...$keys): array
    {
        if ($keys === []) {
            return [];
        }

        $rows = ImportRunRowKey::query()
            ->where('import_run_id', $run->id)
            ->whereIn('key', array_map($this->hash(...), $keys))
            ->where('row_number', '<', $rowNumber)
            ->pluck('row_number', 'key');

        $found = [];

        foreach ($keys as $key) {
            if (isset($rows[$this->hash($key)])) {
                $found[$key] = (int) $rows[$this->hash($key)];
            }
        }

        return $found;
    }

    /**
     * Keep a row's keys for the rows after it. A key an earlier row has
     * stays that row's.
     */
    public function remember(ImportRun $run, int $rowNumber, string ...$keys): void
    {
        if ($keys === []) {
            return;
        }

        ImportRunRowKey::query()->insertOrIgnore(array_map(fn (string $key): array => [
            'import_run_id' => $run->id,
            'key' => $this->hash($key),
            'row_number' => $rowNumber,
        ], array_values(array_unique($keys))));
    }

    /**
     * Drop a run's keys: its check has ended, or is beginning again.
     */
    public function forget(ImportRun $run): void
    {
        ImportRunRowKey::query()->where('import_run_id', $run->id)->delete();
    }

    private function hash(string $key): string
    {
        return hash('sha256', $key);
    }
}
