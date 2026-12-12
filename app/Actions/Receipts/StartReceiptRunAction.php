<?php

declare(strict_types=1);

namespace App\Actions\Receipts;

use App\Enums\ReceiptRunType;
use App\Exceptions\InvariantViolationException;
use App\Jobs\ProcessReceiptRun;
use App\Models\GiftBatch;
use App\Models\ReceiptRun;
use App\Models\User;
use App\Services\Organization\OrganizationSettingsService;
use Illuminate\Support\Facades\DB;

/**
 * Starts a bulk run of receipts or year-end statements. The run is saved
 * first, then handed to the queue, where `ProcessReceiptRunAction` works
 * through it and keeps its counts.
 */
final class StartReceiptRunAction
{
    public function __construct(
        private readonly OrganizationSettingsService $settings,
    ) {}

    /**
     * @param  GiftBatch|null  $batch  The posted batch, for a run of that type.
     * @param  int|null  $taxYear  The calendar year, for a run of statements.
     *
     * @throws InvariantViolationException
     */
    public function handle(ReceiptRunType $type, ?GiftBatch $batch = null, ?int $taxYear = null, ?User $startedBy = null): ReceiptRun
    {
        if (! $this->settings->current()->isReadyForReceipts()) {
            throw new InvariantViolationException(
                'Add the organization\'s legal name and EIN in Settings before issuing receipts.',
            );
        }

        if ($type === ReceiptRunType::Batch && ($batch === null || ! $batch->isPosted())) {
            throw new InvariantViolationException('Receipts are issued for a batch once it is posted.');
        }

        if ($type === ReceiptRunType::AnnualStatements && ($taxYear === null || $taxYear < 1990 || $taxYear > (int) now()->year)) {
            throw new InvariantViolationException('Choose a tax year up to this one.');
        }

        $run = DB::transaction(fn (): ReceiptRun => ReceiptRun::create([
            'type' => $type,
            'gift_batch_id' => $type === ReceiptRunType::Batch ? $batch->id : null,
            'tax_year' => $type === ReceiptRunType::AnnualStatements ? $taxYear : null,
            'created_by' => $startedBy?->id,
        ]));

        ProcessReceiptRun::dispatch($run)->afterCommit();

        return $run;
    }
}
