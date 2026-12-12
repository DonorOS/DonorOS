<?php

declare(strict_types=1);

namespace App\Services\Gifts;

use App\Enums\GiftEntryType;
use App\Models\Gift;
use App\Models\GiftBatch;
use App\Services\Gifts\Data\DuplicateCheck;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Looks for a check that may already have been entered: the same donor and
 * check number in the same batch, or on a gift dated within the past year.
 */
final class DuplicateCheckService
{
    /**
     * @param  int|null  $exceptGiftId  The gift being edited, which is not a duplicate of itself.
     */
    public function find(int $donorId, ?string $checkNumber, ?GiftBatch $batch = null, ?int $exceptGiftId = null): ?DuplicateCheck
    {
        $checkNumber = trim((string) $checkNumber);

        if ($checkNumber === '') {
            return null;
        }

        $same = fn (): Builder => Gift::query()
            ->where('donor_id', $donorId)
            ->where('check_number', $checkNumber)
            ->where('entry_type', GiftEntryType::Gift)
            ->when($exceptGiftId !== null, fn (Builder $gifts) => $gifts->whereKeyNot($exceptGiftId))
            ->orderByDesc('id');

        $gift = ($batch === null ? null : $same()->where('batch_id', $batch->id)->first())
            ?? $same()->where('gift_date', '>=', CarbonImmutable::today()->subYear()->toDateString())->first();

        if (! $gift instanceof Gift) {
            return null;
        }

        return new DuplicateCheck(
            giftId: $gift->id,
            checkNumber: $checkNumber,
            giftDate: CarbonImmutable::parse($gift->gift_date),
            amountCents: $gift->amount_cents,
            currency: $gift->currency,
            inSameBatch: $batch !== null && $gift->batch_id === $batch->id,
        );
    }
}
