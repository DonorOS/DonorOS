<?php

declare(strict_types=1);

namespace App\Actions\Receipts;

use App\Enums\ReceiptChannel;
use App\Exceptions\InvariantViolationException;
use App\Mail\ReceiptMail;
use App\Models\Receipt;
use App\Services\Receipts\ReceiptDeliveryService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

/**
 * Asks for a receipt to be emailed to its recipient, as a PDF of the
 * document that was issued, and records that the email is waiting.
 *
 * It is sent only to someone who has a primary email address and is not
 * marked Do Not Email. The message goes onto the queue once the record of it
 * is saved. Nothing here says that it was emailed: `RecordReceiptEmailAction`
 * records that when the mail provider has accepted the message, or that it
 * could not be sent.
 */
final class SendReceiptAction
{
    public function __construct(
        private readonly ReceiptDeliveryService $delivery,
    ) {}

    /**
     * @throws InvariantViolationException
     */
    public function handle(Receipt $receipt): Receipt
    {
        return DB::transaction(function () use ($receipt): Receipt {
            $receipt = Receipt::query()->whereKey($receipt->getKey())->lockForUpdate()->firstOrFail();

            if ($receipt->isVoided()) {
                throw new InvariantViolationException("Receipt {$receipt->formattedNumber()} is voided and cannot be sent.");
            }

            $plan = $this->delivery->planForReceipt($receipt);

            if ($plan->channel !== ReceiptChannel::Email || $plan->email === null) {
                throw new InvariantViolationException("This receipt cannot be emailed: {$plan->reason}");
            }

            $askedAt = now()->toImmutable()->startOfSecond();

            $receipt->forceFill(['email_queued_at' => $askedAt, 'email_failed_at' => null])->save();

            Mail::to($plan->email)->queue((new ReceiptMail($receipt, $askedAt))->afterCommit());

            return $receipt;
        });
    }
}
