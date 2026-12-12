<?php

declare(strict_types=1);

namespace App\Filament\Resources\Gifts\Schemas;

use App\Actions\Gifts\Data\DesignationData;
use App\Actions\Gifts\Data\GiftData;
use App\Actions\Gifts\Data\SoftCreditData;
use App\Actions\Gifts\Data\TributeData;
use App\Enums\PaymentMethod;
use App\Enums\SoftCreditType;
use App\Enums\TributeType;
use App\Filament\Forms\MoneyInput;
use App\Models\Campaign;
use App\Models\Constituent;
use App\Models\Fund;
use App\Models\Gift;
use App\Models\GiftDesignation;
use App\Models\SoftCredit;
use App\Models\User;

/**
 * Translates between `GiftForm` and the gift actions: submitted values
 * become `GiftData`, and a gift becomes values to fill the form with.
 *
 * Amounts arrive from `MoneyInput` as integer cents.
 */
final class GiftFormState
{
    /**
     * @param  array<string, mixed>  $state
     */
    public static function toGiftData(array $state, ?User $recordedBy = null, bool $asDraft = false): GiftData
    {
        $paymentMethod = self::paymentMethod($state);

        return new GiftData(
            donor: self::constituent($state['donor_id'] ?? null),
            giftDate: (string) $state['gift_date'],
            amountCents: (int) $state['amount'],
            paymentMethod: $paymentMethod,
            designations: self::designations($state),
            fairMarketValueCents: self::fairMarketValueCents($state),
            taxDeductibleCents: self::taxDeductibleCents($state),
            checkNumber: $paymentMethod === PaymentMethod::Check && filled($state['check_number'] ?? null)
                ? (string) $state['check_number']
                : null,
            memo: filled($state['memo'] ?? null) ? (string) $state['memo'] : null,
            // Off means not stated: the gift then takes the donor's own preference.
            isAnonymous: ($state['is_anonymous'] ?? false) ? true : null,
            softCredits: self::softCredits($state),
            tribute: self::tribute($state),
            recordedBy: $recordedBy,
            asDraft: $asDraft,
        );
    }

    /**
     * The accounting changes for `AdjustGiftAction`.
     *
     * @param  array<string, mixed>  $state
     * @return array<string, mixed>
     */
    public static function toAdjustment(array $state): array
    {
        $paymentMethod = self::paymentMethod($state);

        return [
            'donor' => self::constituent($state['donor_id'] ?? null),
            'giftDate' => (string) $state['gift_date'],
            'amountCents' => (int) $state['amount'],
            'paymentMethod' => $paymentMethod,
            'checkNumber' => $paymentMethod === PaymentMethod::Check && filled($state['check_number'] ?? null)
                ? (string) $state['check_number']
                : null,
            'designations' => self::designations($state),
            'fairMarketValueCents' => self::fairMarketValueCents($state),
            'taxDeductibleCents' => self::taxDeductibleCents($state),
        ];
    }

    /**
     * @param  array<string, mixed>  $state
     * @return list<SoftCreditData>
     */
    public static function softCredits(array $state): array
    {
        if (! ($state['has_soft_credits'] ?? false)) {
            return [];
        }

        return array_values(array_map(
            fn (array $row): SoftCreditData => new SoftCreditData(
                self::constituent($row['constituent_id'] ?? null),
                $row['type'] instanceof SoftCreditType ? $row['type'] : SoftCreditType::from((string) $row['type']),
                isset($row['amount']) ? (int) $row['amount'] : null,
            ),
            $state['soft_credits'] ?? [],
        ));
    }

    /**
     * @param  array<string, mixed>  $state
     */
    public static function tribute(array $state): ?TributeData
    {
        if (! ($state['has_tribute'] ?? false)) {
            return null;
        }

        $type = $state['tribute_type'] ?? TributeType::InHonorOf;

        return new TributeData(
            type: $type instanceof TributeType ? $type : TributeType::from((string) $type),
            honoreeName: (string) $state['honoree_name'],
            notifyeeName: filled($state['notifyee_name'] ?? null) ? (string) $state['notifyee_name'] : null,
            notifyeeEmail: filled($state['notifyee_email'] ?? null) ? mb_strtolower((string) $state['notifyee_email']) : null,
        );
    }

    /**
     * The values that fill the form for an existing gift.
     *
     * @return array<string, mixed>
     */
    public static function fromGift(Gift $gift): array
    {
        $gift->loadMissing(['designations', 'softCredits', 'tribute']);

        $isSplit = $gift->designations->count() > 1;
        $first = $gift->designations->first();
        $deductibleInFull = $gift->tax_deductible_cents === $gift->amount_cents - $gift->fair_market_value_cents;

        return [
            'donor_id' => $gift->donor_id,
            'amount' => $gift->amount_cents,
            'gift_date' => $gift->gift_date->toDateString(),
            'payment_method' => $gift->payment_method,
            'check_number' => $gift->check_number,
            'fund_id' => $isSplit ? null : $first?->fund_id,
            'campaign_id' => $isSplit ? null : $first?->campaign_id,
            'split' => $isSplit,
            'designations' => $isSplit
                ? $gift->designations->map(fn (GiftDesignation $row): array => [
                    'fund_id' => $row->fund_id,
                    'campaign_id' => $row->campaign_id,
                    'amount' => $row->amount_cents,
                ])->all()
                : [],
            'has_tax_override' => $gift->fair_market_value_cents !== 0 || ! $deductibleInFull,
            'fair_market_value' => $gift->fair_market_value_cents === 0 ? null : $gift->fair_market_value_cents,
            'tax_deductible' => $deductibleInFull ? null : $gift->tax_deductible_cents,
            ...self::attributionFromGift($gift),
        ];
    }

    /**
     * The values that fill the attribution fields for an existing gift.
     *
     * @return array<string, mixed>
     */
    public static function attributionFromGift(Gift $gift): array
    {
        $gift->loadMissing(['softCredits', 'tribute']);

        return [
            'has_soft_credits' => $gift->softCredits->isNotEmpty(),
            'soft_credits' => $gift->softCredits->map(fn (SoftCredit $row): array => [
                'constituent_id' => $row->constituent_id,
                'type' => $row->type,
                'amount' => $row->amount_cents === $gift->amount_cents ? null : $row->amount_cents,
            ])->all(),
            'has_tribute' => $gift->tribute !== null,
            'tribute_type' => $gift->tribute->type ?? TributeType::InHonorOf,
            'honoree_name' => $gift->tribute?->honoree_name,
            'notifyee_name' => $gift->tribute?->notifyee_name,
            'notifyee_email' => $gift->tribute?->notifyee_email,
            'is_anonymous' => $gift->is_anonymous,
            'memo' => $gift->memo,
        ];
    }

    /**
     * What is left of the gift after the split rows, in cents. Null until
     * the gift amount is a valid amount. Rows not yet filled in count as zero.
     *
     * @param  array<array-key, mixed>  $designations
     */
    public static function remainingCents(?int $giftCents, array $designations): ?int
    {
        if ($giftCents === null) {
            return null;
        }

        $designatedCents = 0;

        foreach ($designations as $row) {
            $designatedCents += is_array($row) ? (MoneyInput::cents($row['amount'] ?? null) ?? 0) : 0;
        }

        return $giftCents - $designatedCents;
    }

    /**
     * @param  array<string, mixed>  $state
     * @return list<DesignationData>
     */
    private static function designations(array $state): array
    {
        if (! ($state['split'] ?? false)) {
            return [new DesignationData(
                self::fund($state['fund_id'] ?? null),
                campaign: self::campaign($state['campaign_id'] ?? null),
            )];
        }

        return array_values(array_map(
            fn (array $row): DesignationData => new DesignationData(
                self::fund($row['fund_id'] ?? null),
                (int) $row['amount'],
                self::campaign($row['campaign_id'] ?? null),
            ),
            $state['designations'] ?? [],
        ));
    }

    /**
     * @param  array<string, mixed>  $state
     */
    private static function fairMarketValueCents(array $state): int
    {
        return ($state['has_tax_override'] ?? false) ? (int) ($state['fair_market_value'] ?? 0) : 0;
    }

    /**
     * @param  array<string, mixed>  $state
     */
    private static function taxDeductibleCents(array $state): ?int
    {
        return ($state['has_tax_override'] ?? false) && isset($state['tax_deductible'])
            ? (int) $state['tax_deductible']
            : null;
    }

    /**
     * @param  array<string, mixed>  $state
     */
    private static function paymentMethod(array $state): PaymentMethod
    {
        $method = $state['payment_method'] ?? PaymentMethod::Check;

        return $method instanceof PaymentMethod ? $method : PaymentMethod::from((string) $method);
    }

    private static function constituent(mixed $id): Constituent
    {
        return Constituent::query()->whereKey($id)->firstOrFail();
    }

    private static function fund(mixed $id): Fund
    {
        return Fund::query()->whereKey($id)->firstOrFail();
    }

    private static function campaign(mixed $id): ?Campaign
    {
        return blank($id) ? null : Campaign::query()->whereKey($id)->firstOrFail();
    }
}
