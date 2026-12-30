<?php

declare(strict_types=1);

namespace App\Actions\Receipts;

use App\Models\Receipt;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Records what became of an email of a receipt: that the mail provider
 * accepted the message, or that it could not be sent.
 *
 * A receipt is emailed when the provider has taken the message, and not
 * before. A message the provider accepts can still fail to arrive: the
 * provider reports that, or the address the mail is sent from receives it,
 * and DonorOS does not see it.
 *
 * A receipt may be asked for again while an earlier email is still on the
 * queue. Each message carries when it was asked for, and only the one last
 * asked for ends the wait or marks the receipt as not sent.
 */
final class RecordReceiptEmailAction
{
    /**
     * The provider accepted the message for this address.
     */
    public function sent(Receipt $receipt, string $address, ?CarbonInterface $askedAt = null): Receipt
    {
        return DB::transaction(function () use ($receipt, $address, $askedAt): Receipt {
            $receipt = Receipt::query()->whereKey($receipt->getKey())->lockForUpdate()->firstOrFail();

            $receipt->forceFill([
                'emailed_to' => $address,
                'emailed_at' => now(),
                ...($this->isLastAskedFor($receipt, $askedAt) ? ['email_queued_at' => null, 'email_failed_at' => null] : []),
            ])->save();

            return $receipt;
        });
    }

    /**
     * The message could not be sent. Why is in the server's log, and is
     * never kept here: a provider's words can hold a donor's details.
     */
    public function failed(Receipt $receipt, ?CarbonInterface $askedAt = null): Receipt
    {
        return DB::transaction(function () use ($receipt, $askedAt): Receipt {
            $receipt = Receipt::query()->whereKey($receipt->getKey())->lockForUpdate()->firstOrFail();

            if ($this->isLastAskedFor($receipt, $askedAt)) {
                $receipt->forceFill(['email_queued_at' => null, 'email_failed_at' => now()])->save();
            }

            return $receipt;
        });
    }

    /**
     * Whether the receipt is still waiting for this message, and not for
     * one asked for since.
     */
    private function isLastAskedFor(Receipt $receipt, ?CarbonInterface $askedAt): bool
    {
        if ($receipt->email_queued_at === null) {
            return false;
        }

        return $askedAt === null || $receipt->email_queued_at->equalTo($askedAt);
    }
}
