<?php

declare(strict_types=1);

namespace App\Actions\Receipts;

use App\Enums\ReceiptChannel;
use App\Enums\ReceiptRunStatus;
use App\Exceptions\InvariantViolationException;
use App\Models\Constituent;
use App\Models\Gift;
use App\Models\Household;
use App\Models\ReceiptRun;
use App\Services\Organization\OrganizationSettingsService;
use App\Services\Receipts\Data\ReceiptDocument;
use App\Services\Receipts\Data\ReceiptRecipient;
use App\Services\Receipts\ReceiptDocumentService;
use App\Services\Receipts\ReceiptPreflightService;
use Illuminate\Support\Facades\DB;

/**
 * Works through a bulk run: issues each receipt, emails the ones that may be
 * emailed, leaves the rest for the printable packet, and holds back anyone
 * who cannot be sent a receipt, with the reason.
 *
 * Each receipt is issued in its own transaction, so one that is refused does
 * not undo the others, and the run's counts are saved as it goes. A run that
 * is started again issues only what is still missing: a gift or a statement
 * already receipted is not receipted twice.
 */
final class ProcessReceiptRunAction
{
    /**
     * How many receipts are issued between saves of the run's progress.
     */
    private const int PROGRESS_EVERY = 20;

    public function __construct(
        private readonly ReceiptPreflightService $preflight,
        private readonly ReceiptDocumentService $documents,
        private readonly IssueReceiptAction $issue,
        private readonly SendReceiptAction $send,
        private readonly OrganizationSettingsService $settings,
    ) {}

    public function handle(ReceiptRun $run): ReceiptRun
    {
        $run = $this->begin($run);

        if ($run->status !== ReceiptRunStatus::Running) {
            return $run;
        }

        $preflight = $this->preflight->forRun($run);
        $issuedBy = $run->createdBy;
        $currency = $this->settings->currency();
        $counts = ['issued_count' => 0, 'emailed_count' => 0, 'print_count' => 0, 'held_count' => 0, 'failed_count' => 0];
        $exceptions = [];

        $run->forceFill(['recipient_count' => count($preflight->recipients)])->save();

        foreach ($preflight->recipients as $index => $recipient) {
            $channel = $recipient->plan->channel;

            if (! $channel->canBeSent()) {
                $counts['held_count']++;
                $exceptions[] = ['name' => $recipient->name, 'reason' => $recipient->plan->reason];

                continue;
            }

            try {
                $document = $this->document($recipient, $run, $currency);

                if ($document === null || $document->giftIds === []) {
                    continue;
                }

                DB::transaction(function () use ($document, $channel, $issuedBy, $run): void {
                    $receipt = $this->issue->handle($document, $channel->deliveryMethod(), $issuedBy, run: $run);

                    if ($channel === ReceiptChannel::Email) {
                        $this->send->handle($receipt);
                    }
                });

                $counts['issued_count']++;
                $counts[$channel === ReceiptChannel::Email ? 'emailed_count' : 'print_count']++;
            } catch (InvariantViolationException $exception) {
                $counts['failed_count']++;
                $exceptions[] = ['name' => $recipient->name, 'reason' => $exception->getMessage()];
            }

            if (($index + 1) % self::PROGRESS_EVERY === 0) {
                $run->forceFill([...$counts, 'exceptions' => $exceptions])->save();
            }
        }

        $run->forceFill([
            ...$counts,
            'exceptions' => $exceptions,
            'status' => ReceiptRunStatus::Finished,
            'finished_at' => now(),
        ])->save();

        return $run;
    }

    /**
     * Mark a run as stopped when its job could not finish. What it issued
     * before stopping stays issued.
     */
    public function fail(ReceiptRun $run, string $reason): ReceiptRun
    {
        return DB::transaction(function () use ($run, $reason): ReceiptRun {
            $run = ReceiptRun::query()->whereKey($run->getKey())->lockForUpdate()->firstOrFail();

            if ($run->status === ReceiptRunStatus::Finished) {
                return $run;
            }

            $run->forceFill([
                'status' => ReceiptRunStatus::Failed,
                'finished_at' => now(),
                'exceptions' => [...$run->exceptions, ['name' => 'This run', 'reason' => $reason]],
            ])->save();

            return $run;
        });
    }

    /**
     * Take a run that is waiting, or pick up one that was interrupted.
     */
    private function begin(ReceiptRun $run): ReceiptRun
    {
        return DB::transaction(function () use ($run): ReceiptRun {
            $run = ReceiptRun::query()->whereKey($run->getKey())->lockForUpdate()->firstOrFail();

            if ($run->status->isPending()) {
                $run->forceFill(['status' => ReceiptRunStatus::Running, 'started_at' => $run->started_at ?? now()])->save();
            }

            return $run;
        });
    }

    /**
     * @throws InvariantViolationException
     */
    private function document(ReceiptRecipient $recipient, ReceiptRun $run, string $currency): ?ReceiptDocument
    {
        if ($recipient->giftId !== null) {
            $gift = Gift::query()->find($recipient->giftId);

            return $gift === null ? null : $this->documents->forGift($gift);
        }

        $year = (int) $run->tax_year;

        if ($recipient->householdId !== null) {
            $household = Household::query()->find($recipient->householdId);

            return $household === null ? null : $this->documents->forHouseholdYear($household, $year, $currency);
        }

        $constituent = Constituent::query()->find($recipient->constituentId);

        return $constituent === null ? null : $this->documents->forConstituentYear($constituent, $year, $currency);
    }
}
