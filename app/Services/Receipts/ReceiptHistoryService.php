<?php

declare(strict_types=1);

namespace App\Services\Receipts;

use App\Models\Constituent;
use App\Models\Gift;
use App\Models\Household;
use App\Models\Receipt;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * The receipts on record for a gift, a person, or a household, newest
 * first. Voided receipts stay in the history.
 */
final class ReceiptHistoryService
{
    /**
     * @return Collection<int, Receipt>
     */
    public function forGift(Gift $gift): Collection
    {
        return $this->newestFirst($this->giftReceipts($gift));
    }

    /**
     * A person's own receipts and statements, and the joint statements of
     * their household.
     *
     * @return Collection<int, Receipt>
     */
    public function forConstituent(Constituent $constituent): Collection
    {
        return $this->newestFirst($this->constituentReceipts($constituent));
    }

    /**
     * A household's joint statements, and the receipts of its members.
     *
     * @return Collection<int, Receipt>
     */
    public function forHousehold(Household $household): Collection
    {
        return $this->newestFirst($this->householdReceipts($household));
    }

    /**
     * @return Builder<Receipt>
     */
    public function giftReceipts(Gift $gift): Builder
    {
        return Receipt::query()->whereHas('gifts', fn (Builder $gifts) => $gifts->whereKey($gift->id));
    }

    /**
     * @return Builder<Receipt>
     */
    public function constituentReceipts(Constituent $constituent): Builder
    {
        return Receipt::query()->where(fn (Builder $receipts) => $receipts
            ->where('constituent_id', $constituent->id)
            ->when(
                $constituent->household_id !== null,
                fn (Builder $receipts) => $receipts->orWhere('household_id', $constituent->household_id),
            ));
    }

    /**
     * @return Builder<Receipt>
     */
    public function householdReceipts(Household $household): Builder
    {
        return Receipt::query()->where(fn (Builder $receipts) => $receipts
            ->where('household_id', $household->id)
            ->orWhereIn('constituent_id', Constituent::query()->where('household_id', $household->id)->select('id')));
    }

    /**
     * @param  Builder<Receipt>  $receipts
     * @return Collection<int, Receipt>
     */
    private function newestFirst(Builder $receipts): Collection
    {
        return $receipts->with('replacedBy')->orderByDesc('receipt_number')->get();
    }
}
