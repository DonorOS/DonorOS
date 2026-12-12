<?php

declare(strict_types=1);

namespace App\Actions\Gifts;

use App\Actions\Gifts\Data\SoftCreditData;
use App\Actions\Gifts\Data\TributeData;
use App\Exceptions\InvariantViolationException;
use App\Models\Gift;
use App\Models\User;
use App\Services\Gifts\SoftCreditRulesService;
use Illuminate\Support\Facades\DB;

/**
 * Changes who is recognized for a gift and how it is described: its soft
 * credits, its tribute, its memo, and whether it is anonymous.
 *
 * None of these reaches the accounting system or a receipt, so they stay
 * editable after a gift is posted. The amount, date, donor, and designations
 * do not: correct those with `AdjustGiftAction`.
 */
final class UpdateGiftAttributionAction
{
    public function __construct(
        private readonly SoftCreditRulesService $softCreditRules,
    ) {}

    /**
     * @param  list<SoftCreditData>  $softCredits  The complete set. A credit that is left out is removed.
     * @param  TributeData|null  $tribute  Null removes the tribute.
     *
     * @throws InvariantViolationException
     */
    public function handle(
        Gift $gift,
        array $softCredits,
        ?TributeData $tribute,
        ?string $memo,
        bool $isAnonymous,
        ?User $updatedBy = null,
    ): Gift {
        return DB::transaction(function () use ($gift, $softCredits, $tribute, $memo, $isAnonymous, $updatedBy): Gift {
            $gift = Gift::query()->whereKey($gift->getKey())->lockForUpdate()->firstOrFail();

            if ($gift->isReversal()) {
                throw new InvariantViolationException('A reversal is part of a correction and cannot be changed.');
            }

            $resolved = $this->softCreditRules->resolve($gift->donor_id, $gift->amount_cents, $softCredits);
            $kept = [];

            foreach ($resolved as [$softCredit, $amountCents]) {
                $kept[] = $gift->softCredits()->updateOrCreate(
                    ['constituent_id' => $softCredit->constituent->id],
                    ['type' => $softCredit->type, 'amount_cents' => $amountCents],
                )->id;
            }

            $gift->softCredits()->whereNotIn('id', $kept)->delete();
            $gift->softCredits()->whereIn('id', $kept)->whereNull('created_by')->update(['created_by' => $updatedBy?->id]);

            if ($tribute === null) {
                $gift->tribute()->delete();
            } else {
                $gift->tribute()->updateOrCreate([], $tribute->toAttributes());
            }

            $gift->forceFill([
                'memo' => filled($memo) ? trim((string) $memo) : null,
                'is_anonymous' => $isAnonymous,
            ])->save();

            return $gift->unsetRelations();
        });
    }
}
