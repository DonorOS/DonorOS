<?php

declare(strict_types=1);

namespace App\Filament\Resources\GiftBatches\Schemas;

use App\Actions\Gifts\Data\GiftBatchData;
use App\Enums\PaymentMethod;
use App\Models\Campaign;
use App\Models\Fund;
use App\Models\GiftBatch;

/**
 * Translates between `GiftBatchForm` and `ManageGiftBatchAction`.
 */
final class GiftBatchFormState
{
    /**
     * @param  array<string, mixed>  $state
     */
    public static function toData(array $state, string $currency = 'USD'): GiftBatchData
    {
        $method = $state['default_payment_method'] ?? PaymentMethod::Check;

        return new GiftBatchData(
            name: filled($state['name'] ?? null) ? (string) $state['name'] : null,
            depositDate: filled($state['deposit_date'] ?? null) ? (string) $state['deposit_date'] : null,
            defaultPaymentMethod: $method instanceof PaymentMethod ? $method : PaymentMethod::from((string) $method),
            defaultFund: blank($state['default_fund_id'] ?? null) ? null : Fund::query()->whereKey($state['default_fund_id'])->firstOrFail(),
            defaultCampaign: blank($state['default_campaign_id'] ?? null) ? null : Campaign::query()->whereKey($state['default_campaign_id'])->firstOrFail(),
            expectedCount: filled($state['expected_count'] ?? null) ? (int) $state['expected_count'] : null,
            expectedTotalCents: isset($state['expected_total']) ? (int) $state['expected_total'] : null,
            currency: $currency,
        );
    }

    /**
     * The values that fill the form for an existing batch.
     *
     * @return array<string, mixed>
     */
    public static function fromBatch(GiftBatch $batch): array
    {
        return [
            'name' => $batch->name,
            'deposit_date' => $batch->deposit_date?->toDateString(),
            'default_payment_method' => $batch->default_payment_method->value,
            'default_fund_id' => $batch->default_fund_id,
            'default_campaign_id' => $batch->default_campaign_id,
            'expected_count' => $batch->expected_count,
            'expected_total' => $batch->expected_total_cents,
        ];
    }
}
