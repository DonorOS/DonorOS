<?php

declare(strict_types=1);

namespace App\Actions\Payments;

use App\Actions\Gifts\ReverseGiftAction;
use App\Actions\Payments\Concerns\KeepsGatewayReferences;
use App\Actions\Payments\Data\WebhookOutcome;
use App\Contracts\Payments\Data\PaymentReturned;
use App\Enums\GiftEntryType;
use App\Exceptions\InvariantViolationException;
use App\Models\Gift;
use App\Services\Money\MoneyService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Records money a gateway returned to a donor as a reversal of the gift.
 * The gift itself is never changed.
 *
 * A refund arrives as the total refunded so far, so only the part that the
 * ledger does not already show is reversed, and never more than still
 * stands. The reversal carries an identifier of its own, so a refund that
 * is reported again changes nothing.
 */
final class ReverseGatewayGiftAction
{
    use KeepsGatewayReferences;

    public function __construct(
        private readonly ReverseGiftAction $reverse,
        private readonly MoneyService $money,
    ) {}

    /**
     * @throws InvariantViolationException
     */
    public function handle(string $provider, PaymentReturned $return): WebhookOutcome
    {
        return DB::transaction(function () use ($provider, $return): WebhookOutcome {
            $recorded = Gift::query()
                ->where('processor', $provider)
                ->where('processor_payment_id', $return->reference)
                ->exists();

            if ($recorded) {
                return WebhookOutcome::skipped('Already recorded.');
            }

            $entries = $this->entriesFor($provider, $return->paymentIds);
            $gift = $entries->first(fn (Gift $entry): bool => $entry->standingCents() > 0);

            if ($entries->isEmpty()) {
                return WebhookOutcome::skipped('No gift is on record for this payment.');
            }

            if ($gift === null) {
                return WebhookOutcome::skipped('The gift for this payment is already reversed in full.');
            }

            $amountCents = min($gift->standingCents(), $return->isRunningTotal
                ? $return->amountCents - $this->alreadyReturned($entries, $return)
                : $return->amountCents);

            if ($amountCents <= 0) {
                return WebhookOutcome::skipped('The ledger already shows this amount as returned.');
            }

            $this->reverse->handle(
                $gift,
                $return->reason,
                $amountCents,
                $return->returnedAt->toDateString(),
                processor: $provider,
                processorPaymentId: $return->reference,
            );

            $gift->loadMissing('donor');

            return WebhookOutcome::processed(
                "Reversed {$this->money->format($amountCents, $gift->currency)} of gift {$gift->id} from {$gift->donor->display_name}: ".mb_strtolower($return->reason->getLabel()).'.',
            );
        });
    }

    /**
     * The gift recorded for a payment, with any corrected entries that have
     * replaced it, oldest first.
     *
     * @param  list<string>  $paymentIds
     * @return Collection<int, Gift>
     */
    private function entriesFor(string $provider, array $paymentIds): Collection
    {
        $entries = Gift::query()
            ->posted()
            ->where('entry_type', GiftEntryType::Gift)
            ->where('processor', $provider)
            ->whereIn('processor_payment_id', $paymentIds)
            ->orderBy('id')
            ->get();

        if ($entries->isNotEmpty()) {
            return $entries;
        }

        $key = $this->referencedKey($provider, new Gift, $paymentIds);
        $entries = new Collection;
        $gift = $key === null ? null : Gift::query()->posted()->whereKey($key)->first();

        while ($gift !== null) {
            $entries->push($gift);
            $gift = $gift->replacement()->posted()->first();
        }

        return $entries;
    }

    /**
     * What the ledger already shows as returned for the same reason, across
     * the gift and its corrected entries.
     *
     * @param  Collection<int, Gift>  $entries
     */
    private function alreadyReturned(Collection $entries, PaymentReturned $return): int
    {
        return -1 * (int) Gift::query()
            ->posted()
            ->whereIn('reverses_gift_id', $entries->modelKeys())
            ->where('reversal_reason', $return->reason)
            ->sum('amount_cents');
    }
}
