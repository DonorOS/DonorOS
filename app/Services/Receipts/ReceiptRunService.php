<?php

declare(strict_types=1);

namespace App\Services\Receipts;

use App\Enums\GiftBatchStatus;
use App\Enums\ReceiptRunStatus;
use App\Models\Gift;
use App\Models\GiftBatch;
use App\Models\ReceiptRun;
use Illuminate\Database\Eloquent\Collection;

/**
 * What the receipts hub shows: the runs so far, and what is waiting to be
 * receipted.
 */
final class ReceiptRunService
{
    /**
     * @return Collection<int, ReceiptRun>
     */
    public function recent(int $limit = 20): Collection
    {
        return ReceiptRun::query()->with(['batch', 'createdBy'])->orderByDesc('id')->limit($limit)->get();
    }

    /**
     * Whether any run is waiting or in progress.
     */
    public function hasPending(): bool
    {
        return ReceiptRun::query()->whereIn('status', [ReceiptRunStatus::Queued, ReceiptRunStatus::Running])->exists();
    }

    public function unacknowledgedCount(): int
    {
        return Gift::query()->unacknowledged()->count();
    }

    /**
     * Posted batches that still hold gifts without a receipt, newest first,
     * each with how many.
     *
     * @return array<int, string>
     */
    public function batchesAwaitingReceipts(): array
    {
        $waiting = Gift::query()
            ->unacknowledged()
            ->whereNotNull('gifts.batch_id')
            ->toBase()
            ->selectRaw('gifts.batch_id, count(*) as waiting')
            ->groupBy('gifts.batch_id')
            ->pluck('waiting', 'batch_id');

        return GiftBatch::query()
            ->whereKey($waiting->keys()->all())
            ->where('status', GiftBatchStatus::Posted)
            ->orderByDesc('id')
            ->limit(100)
            ->get()
            ->mapWithKeys(fn (GiftBatch $batch): array => [
                $batch->id => ($batch->name ?? "Batch {$batch->id}").' · '.$waiting->get($batch->id).' to receipt',
            ])
            ->all();
    }

    /**
     * The calendar years a statement can be issued for: this year and the
     * six before it.
     *
     * @return array<int, string>
     */
    public function statementYears(): array
    {
        $years = [];

        foreach (range((int) now()->year, (int) now()->year - 6) as $year) {
            $years[$year] = (string) $year;
        }

        return $years;
    }
}
