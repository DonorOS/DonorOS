<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Enums\ImportRowStatus;
use App\Models\ImportRun;

/**
 * A run's rows counted by what became of them. While a run is worked
 * through, its figures are counters that move with it. These are the rows
 * themselves, counted when the check ends, when the import ends or stops,
 * and when an import that stopped is carried on.
 */
final class ImportRowCounts
{
    /**
     * What the check found.
     *
     * @return array{new_count: int, match_count: int, issue_count: int}
     */
    public function found(ImportRun $run): array
    {
        $rows = $this->byStatus($run);

        return [
            'new_count' => $rows[ImportRowStatus::New->value] ?? 0,
            'match_count' => $rows[ImportRowStatus::Match->value] ?? 0,
            'issue_count' => $rows[ImportRowStatus::Issue->value] ?? 0,
        ];
    }

    /**
     * What the import has done: with every row of the run, or with the
     * rows up to and including one.
     *
     * @return array{created_count: int, updated_count: int, skipped_count: int, failed_count: int, processed_count: int}
     */
    public function imported(ImportRun $run, ?int $throughRow = null): array
    {
        $rows = $this->byStatus($run, $throughRow);

        $counts = [
            'created_count' => $rows[ImportRowStatus::Created->value] ?? 0,
            'updated_count' => $rows[ImportRowStatus::Updated->value] ?? 0,
            'skipped_count' => $rows[ImportRowStatus::Skipped->value] ?? 0,
            'failed_count' => $rows[ImportRowStatus::Failed->value] ?? 0,
        ];

        return [...$counts, 'processed_count' => array_sum($counts)];
    }

    /**
     * @return array<string, int>
     */
    private function byStatus(ImportRun $run, ?int $throughRow = null): array
    {
        $rows = $run->rows()->toBase()
            ->when($throughRow !== null, fn ($query) => $query->where('row_number', '<=', $throughRow))
            ->selectRaw('status, count(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $counts = [];

        foreach ($rows as $status => $total) {
            $counts[(string) $status] = (int) $total;
        }

        return $counts;
    }
}
