<?php

declare(strict_types=1);

namespace App\Actions\Gifts;

use App\Exceptions\InvariantViolationException;
use App\Models\Gift;
use Illuminate\Support\Facades\DB;

/**
 * Deletes a gift that was never posted. A posted gift is reversed instead.
 */
final class DiscardDraftGiftAction
{
    /**
     * @throws InvariantViolationException
     */
    public function handle(Gift $draft): void
    {
        DB::transaction(function () use ($draft): void {
            $gift = Gift::query()->whereKey($draft->getKey())->lockForUpdate()->firstOrFail();

            if ($gift->isPosted()) {
                throw new InvariantViolationException("Gift {$gift->id} is posted. Reverse it instead.");
            }

            $gift->delete();
        });
    }
}
