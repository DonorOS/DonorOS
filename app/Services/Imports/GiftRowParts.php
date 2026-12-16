<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Enums\ImportRowStatus;
use App\Enums\ImportType;
use App\Models\ImportRun;
use App\Models\ImportRunRow;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * The rows of a run that share a gift's legacy ID. They are the parts of
 * one gift, each a designation of it, and are checked and imported
 * together: a problem with one holds all of them back.
 *
 * The rows are found by the index on a row's `source_id`, and no more of
 * them are read than a gift may have, so the work is the same wherever in
 * a run a gift is.
 */
final class GiftRowParts
{
    /**
     * The most rows one gift can be split across.
     */
    public const int MOST = 50;

    /**
     * The rows before a row that give the same gift ID, in order. One
     * more than a gift may have is read, to tell when it has too many.
     *
     * @return Collection<int, ImportRunRow>
     */
    public function before(ImportRun $run, int $rowNumber, string $legacyId): Collection
    {
        return $this->sharing($run, ImportRunRow::sourceId($legacyId))
            ->where('row_number', '<', $rowNumber)
            ->orderBy('row_number')
            ->limit(self::MOST + 1)
            ->get();
    }

    /**
     * The rows that are imported with a row, in order, each locked until
     * the transaction ends: the row itself, and the rows that share its
     * gift ID. Whoever imports a gift takes its rows in this order, so
     * two workers never wait on each other.
     *
     * @return Collection<int, ImportRunRow>
     */
    public function lockedWith(ImportRun $run, ImportRunRow $row): Collection
    {
        return $this->with($run, $row)->orderBy('row_number')->limit(self::MOST + 1)->lockForUpdate()->get();
    }

    /**
     * Find what the check found for the earlier rows of a gift again, now
     * that a later row has been read.
     *
     * @param  array{status: ImportRowStatus, message: string|null, gift_id: int|null}  $finding
     */
    public function mark(ImportRun $run, int $beforeRow, string $legacyId, array $finding): void
    {
        $this->sharing($run, ImportRunRow::sourceId($legacyId))
            ->where('row_number', '<', $beforeRow)
            ->whereIn('status', ImportRowStatus::importableValues())
            ->update(['status' => $finding['status']->value, 'message' => $finding['message'], 'gift_id' => $finding['gift_id']]);
    }

    /**
     * Leave a note with a row that passed the check as new.
     */
    public function note(ImportRunRow $row, string $note): void
    {
        ImportRunRow::query()->whereKey($row->getKey())->where('status', ImportRowStatus::New)->update(['message' => $note]);
    }

    /**
     * Mark every row imported with a row as not imported, unless it has
     * been taken up since.
     */
    public function refuse(ImportRun $run, ImportRunRow $row, string $reason): int
    {
        return $this->with($run, $row)
            ->whereIn('status', ImportRowStatus::importableValues())
            ->update([
                'status' => ImportRowStatus::Failed->value,
                'message' => $reason,
                'gift_id' => null,
                'fund_id' => null,
                'campaign_id' => null,
                'interaction_id' => null,
            ]);
    }

    /**
     * @return Builder<ImportRunRow>
     */
    private function with(ImportRun $run, ImportRunRow $row): Builder
    {
        // Only gifts are made of several rows. Two rows of any other kind that share an ID are the same record twice.
        return $run->type !== ImportType::Gifts || $row->source_id === null
            ? ImportRunRow::query()->whereKey($row->getKey())
            : $this->sharing($run, $row->source_id);
    }

    /**
     * @return Builder<ImportRunRow>
     */
    private function sharing(ImportRun $run, string $sourceId): Builder
    {
        return ImportRunRow::query()->where('import_run_id', $run->id)->where('source_id', $sourceId);
    }
}
