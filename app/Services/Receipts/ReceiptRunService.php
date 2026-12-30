<?php

declare(strict_types=1);

namespace App\Services\Receipts;

use App\Enums\GiftBatchStatus;
use App\Enums\ReceiptRunStatus;
use App\Models\Gift;
use App\Models\GiftBatch;
use App\Models\Receipt;
use App\Models\ReceiptRun;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * What the receipts hub shows: the runs so far, and what is waiting to be
 * receipted.
 */
final class ReceiptRunService
{
    /**
     * How long the Receipts tab keeps saying that a receipt could not be
     * emailed. The receipt's own line says so for as long as it is true.
     */
    public const int NOT_EMAILED_SHOWN_DAYS = 30;

    /**
     * The most receipts that could not be emailed that are listed at once.
     */
    public const int NOT_EMAILED_LISTED = 50;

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

    /**
     * How many receipts have an email on the queue that no mail provider
     * has taken yet.
     */
    public function waitingToBeEmailedCount(): int
    {
        return Receipt::query()->waitingToBeEmailed()->count();
    }

    /**
     * How many receipts in force could not be emailed lately.
     */
    public function notEmailedCount(): int
    {
        return $this->notEmailed()->count();
    }

    /**
     * The receipts that could not be emailed lately, the latest first, each
     * with whom it is for.
     *
     * @return Collection<int, Receipt>
     */
    public function notEmailedReceipts(int $limit = self::NOT_EMAILED_LISTED): Collection
    {
        return $this->notEmailed()
            ->with(['constituent', 'household.members'])
            ->orderByDesc('email_failed_at')
            ->orderByDesc('id')
            ->limit($limit)
            ->get();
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

    /**
     * Receipts in force whose last email could not be sent, within the days
     * the tab shows.
     *
     * @return Builder<Receipt>
     */
    private function notEmailed(): Builder
    {
        return Receipt::query()->notEmailedSince(now()->subDays(self::NOT_EMAILED_SHOWN_DAYS));
    }
}
