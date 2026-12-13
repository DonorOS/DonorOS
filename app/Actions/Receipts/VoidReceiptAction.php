<?php

declare(strict_types=1);

namespace App\Actions\Receipts;

use App\Events\ReceiptVoided;
use App\Exceptions\InvariantViolationException;
use App\Models\Receipt;
use App\Services\Events\DomainEventDispatcher;
use Illuminate\Support\Facades\DB;

/**
 * Voids a receipt. The receipt stays on record with the reason it was
 * voided, and the gifts it listed return to the queue of gifts waiting to be
 * acknowledged.
 */
final class VoidReceiptAction
{
    public function __construct(
        private readonly DomainEventDispatcher $events,
    ) {}

    /**
     * @throws InvariantViolationException
     */
    public function handle(Receipt $receipt, string $reason): Receipt
    {
        $reason = trim($reason);

        if ($reason === '') {
            throw new InvariantViolationException('Say why the receipt is being voided.');
        }

        if (mb_strlen($reason) > 255) {
            throw new InvariantViolationException('The reason can be at most 255 characters.');
        }

        return DB::transaction(function () use ($receipt, $reason): Receipt {
            $receipt = Receipt::query()->whereKey($receipt->getKey())->lockForUpdate()->firstOrFail();

            if ($receipt->isVoided()) {
                throw new InvariantViolationException("Receipt {$receipt->formattedNumber()} is already voided.");
            }

            $receipt->forceFill(['voided_at' => now(), 'void_reason' => $reason])->save();

            $this->events->raise(ReceiptVoided::from($receipt));

            return $receipt;
        });
    }
}
