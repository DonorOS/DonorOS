<?php

declare(strict_types=1);

namespace App\Actions\Receipts;

use App\Enums\ReceiptChannel;
use App\Enums\ReceiptRunRecipientStatus;
use App\Enums\ReceiptRunStatus;
use App\Exceptions\InvariantViolationException;
use App\Models\Constituent;
use App\Models\Gift;
use App\Models\Household;
use App\Models\ReceiptRun;
use App\Models\ReceiptRunRecipient;
use App\Models\User;
use App\Services\Organization\OrganizationSettingsService;
use App\Services\Receipts\Data\ReceiptDocument;
use App\Services\Receipts\ReceiptDocumentService;
use App\Services\Receipts\ReceiptPreflightService;
use Illuminate\Support\Facades\DB;

/**
 * Works through a bulk run a slice at a time: issues each receipt, emails
 * the ones that may be emailed, leaves the rest for the printable packet,
 * and holds back anyone who cannot be sent a receipt, with the reason.
 *
 * The run's recipients are listed when it begins. A recipient's receipt and
 * what became of the recipient are saved together, under a lock on the
 * recipient's row, so one that is refused does not undo the others and none
 * is receipted twice, whether the run was interrupted or two workers took
 * it up at the same moment. A later run issues only what is still missing.
 */
final class ProcessReceiptRunAction
{
    /**
     * The most receipts one call issues. The job that calls it is short
     * enough for the queue never to hand it to a second worker.
     */
    public const int SLICE_RECIPIENTS = 25;

    private const int SLICE_SECONDS = 30;

    public function __construct(
        private readonly ReceiptPreflightService $preflight,
        private readonly ReceiptDocumentService $documents,
        private readonly IssueReceiptAction $issue,
        private readonly SendReceiptAction $send,
        private readonly OrganizationSettingsService $settings,
    ) {}

    /**
     * Issue the next receipts of the run. It is finished when no recipient
     * is left, and is still running when there are more to take up.
     */
    public function handle(ReceiptRun $run, int $recipients = self::SLICE_RECIPIENTS): ReceiptRun
    {
        $run = $this->begin($run);

        if ($run->status !== ReceiptRunStatus::Running) {
            return $run;
        }

        $deadline = hrtime(true) + self::SLICE_SECONDS * 1_000_000_000;
        $issuedBy = $run->createdBy;
        $currency = $this->settings->currency();

        $slice = $run->recipients()
            ->where('status', ReceiptRunRecipientStatus::Pending)
            ->orderBy('position')
            ->limit(max(1, $recipients))
            ->get();

        foreach ($slice as $recipient) {
            $this->receipt($run, $recipient, $issuedBy, $currency);

            if (hrtime(true) >= $deadline) {
                break;
            }
        }

        return DB::transaction(function () use ($run): ReceiptRun {
            $run = ReceiptRun::query()->whereKey($run->getKey())->lockForUpdate()->firstOrFail();

            if ($run->status !== ReceiptRunStatus::Running) {
                return $run;
            }

            $isFinished = $run->recipients()->where('status', ReceiptRunRecipientStatus::Pending)->doesntExist();

            $run->forceFill([
                ...$this->tally($run),
                ...($isFinished ? ['status' => ReceiptRunStatus::Finished, 'finished_at' => now()] : []),
            ])->save();

            return $run;
        });
    }

    /**
     * Mark a run as stopped when its job could not finish. What it issued
     * before stopping stays issued.
     */
    public function fail(ReceiptRun $run, string $reason): ReceiptRun
    {
        return DB::transaction(function () use ($run, $reason): ReceiptRun {
            $run = ReceiptRun::query()->whereKey($run->getKey())->lockForUpdate()->firstOrFail();

            if (! $run->status->isPending()) {
                return $run;
            }

            $tally = $run->recipients()->exists() ? $this->tally($run) : ['exceptions' => $run->exceptions];

            $run->forceFill([
                ...$tally,
                'status' => ReceiptRunStatus::Failed,
                'finished_at' => now(),
                'exceptions' => [...$tally['exceptions'], ['name' => 'This run', 'reason' => $reason]],
            ])->save();

            return $run;
        });
    }

    /**
     * Take a run that is waiting and list its recipients, or pick up one
     * that is under way.
     */
    private function begin(ReceiptRun $run): ReceiptRun
    {
        return DB::transaction(function () use ($run): ReceiptRun {
            $run = ReceiptRun::query()->whereKey($run->getKey())->lockForUpdate()->firstOrFail();

            if ($run->status !== ReceiptRunStatus::Queued) {
                return $run;
            }

            $recipients = $this->preflight->forRun($run)->recipients;

            foreach (array_chunk($recipients, 500, preserve_keys: true) as $chunk) {
                $rows = [];

                foreach ($chunk as $index => $recipient) {
                    $channel = $recipient->plan->channel;

                    $rows[] = [
                        'receipt_run_id' => $run->id,
                        'position' => $index + 1,
                        'name' => $recipient->name,
                        'gift_id' => $recipient->giftId,
                        'constituent_id' => $recipient->constituentId,
                        'household_id' => $recipient->householdId,
                        'channel' => $channel->value,
                        'status' => ($channel->canBeSent() ? ReceiptRunRecipientStatus::Pending : ReceiptRunRecipientStatus::Held)->value,
                        'reason' => $channel->canBeSent() ? null : $recipient->plan->reason,
                    ];
                }

                ReceiptRunRecipient::query()->insert($rows);
            }

            $run->forceFill([
                'status' => ReceiptRunStatus::Running,
                'started_at' => now(),
                'recipient_count' => count($recipients),
                ...$this->tally($run),
            ])->save();

            return $run;
        });
    }

    /**
     * Issue one recipient's receipt, and save what became of the recipient
     * with it. A recipient taken up since the slice was read is passed
     * over. A rule that refuses the receipt gives its own reason.
     */
    private function receipt(ReceiptRun $run, ReceiptRunRecipient $recipient, ?User $issuedBy, string $currency): void
    {
        try {
            DB::transaction(function () use ($run, $recipient, $issuedBy, $currency): void {
                $recipient = ReceiptRunRecipient::query()->whereKey($recipient->getKey())->lockForUpdate()->first();

                if ($recipient === null || $recipient->status !== ReceiptRunRecipientStatus::Pending) {
                    return;
                }

                $document = $this->document($recipient, $run, $currency);

                if ($document === null || $document->giftIds === []) {
                    $recipient->forceFill([
                        'status' => ReceiptRunRecipientStatus::Skipped,
                        'reason' => 'Nothing was left to receipt.',
                    ])->save();

                    return;
                }

                $receipt = $this->issue->handle($document, $recipient->channel->deliveryMethod(), $issuedBy, run: $run);

                if ($recipient->channel === ReceiptChannel::Email) {
                    $this->send->handle($receipt);
                }

                $recipient->forceFill(['status' => ReceiptRunRecipientStatus::Issued, 'receipt_id' => $receipt->id])->save();
            });
        } catch (InvariantViolationException $exception) {
            ReceiptRunRecipient::query()
                ->whereKey($recipient->getKey())
                ->where('status', ReceiptRunRecipientStatus::Pending)
                ->update(['status' => ReceiptRunRecipientStatus::Failed, 'reason' => $exception->getMessage()]);
        }
    }

    /**
     * What the run has done so far, counted from its recipients, and
     * everyone held back or refused, with the reason.
     *
     * @return array{issued_count: int, emailed_count: int, print_count: int, held_count: int, failed_count: int, exceptions: list<array{name: string, reason: string}>}
     */
    private function tally(ReceiptRun $run): array
    {
        $byStatus = $run->recipients()->toBase()
            ->selectRaw('status, count(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');
        $count = fn (ReceiptRunRecipientStatus $status): int => (int) ($byStatus[$status->value] ?? 0);

        $emailed = $run->recipients()
            ->where('status', ReceiptRunRecipientStatus::Issued)
            ->where('channel', ReceiptChannel::Email)
            ->count();

        $exceptions = [];

        $refused = $run->recipients()
            ->whereIn('status', [ReceiptRunRecipientStatus::Held, ReceiptRunRecipientStatus::Failed])
            ->orderBy('position')
            ->get(['name', 'reason']);

        foreach ($refused as $recipient) {
            $exceptions[] = ['name' => $recipient->name, 'reason' => (string) $recipient->reason];
        }

        return [
            'issued_count' => $count(ReceiptRunRecipientStatus::Issued),
            'emailed_count' => $emailed,
            'print_count' => $count(ReceiptRunRecipientStatus::Issued) - $emailed,
            'held_count' => $count(ReceiptRunRecipientStatus::Held),
            'failed_count' => $count(ReceiptRunRecipientStatus::Failed),
            'exceptions' => $exceptions,
        ];
    }

    /**
     * @throws InvariantViolationException
     */
    private function document(ReceiptRunRecipient $recipient, ReceiptRun $run, string $currency): ?ReceiptDocument
    {
        if ($recipient->gift_id !== null) {
            $gift = Gift::query()->find($recipient->gift_id);

            return $gift === null ? null : $this->documents->forGift($gift);
        }

        $year = (int) $run->tax_year;

        if ($recipient->household_id !== null) {
            $household = Household::query()->find($recipient->household_id);

            return $household === null ? null : $this->documents->forHouseholdYear($household, $year, $currency);
        }

        $constituent = $recipient->constituent_id === null ? null : Constituent::query()->find($recipient->constituent_id);

        return $constituent === null ? null : $this->documents->forConstituentYear($constituent, $year, $currency);
    }
}
