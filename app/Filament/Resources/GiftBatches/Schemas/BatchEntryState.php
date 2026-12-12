<?php

declare(strict_types=1);

namespace App\Filament\Resources\GiftBatches\Schemas;

use App\Actions\Gifts\Data\DesignationData;
use App\Actions\Gifts\Data\GiftData;
use App\Enums\PaymentMethod;
use App\Models\Campaign;
use App\Models\Constituent;
use App\Models\Fund;
use App\Models\GiftBatch;
use App\Models\User;
use App\Services\Money\MoneyService;
use Closure;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * The rapid-entry row of a batch: one check being keyed.
 *
 * It holds what was typed. The amount stays text until `MoneyService` turns
 * it into cents, so it never passes through a float.
 */
final class BatchEntryState
{
    /**
     * An empty row that starts from the batch's defaults. Its token names
     * the row, so that a row sent twice is saved once.
     *
     * @return array{token: string, donor_id: int|null, amount: string, check_number: string, gift_date: string, fund_id: int|null, campaign_id: int|null}
     */
    public static function blank(GiftBatch $batch): array
    {
        return [
            'token' => (string) Str::uuid(),
            'donor_id' => null,
            'amount' => '',
            'check_number' => '',
            'gift_date' => ($batch->deposit_date ?? today())->toDateString(),
            'fund_id' => $batch->default_fund_id,
            'campaign_id' => $batch->default_campaign_id,
        ];
    }

    /**
     * @return array<string, list<mixed>>
     */
    public static function rules(): array
    {
        return [
            'entry.donor_id' => ['required', 'integer', Rule::exists('constituents', 'id')->whereNull('archived_at')],
            'entry.amount' => ['required', 'string', function (string $attribute, mixed $value, Closure $fail): void {
                $money = app(MoneyService::class);

                if (! $money->isValid((string) $value) || $money->toCents((string) $value) <= 0) {
                    $fail('Enter an amount such as 1,250.00.');
                }
            }],
            'entry.check_number' => ['nullable', 'string', 'max:32'],
            'entry.gift_date' => ['required', 'date'],
            'entry.fund_id' => ['required', 'integer', Rule::exists('funds', 'id')],
            'entry.campaign_id' => ['nullable', 'integer', Rule::exists('campaigns', 'id')],
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function messages(): array
    {
        return [
            'entry.donor_id.required' => 'Choose who the gift is from.',
            'entry.amount.required' => 'Enter the amount.',
            'entry.gift_date.required' => 'Enter the gift date.',
            'entry.fund_id.required' => 'Choose a fund.',
        ];
    }

    /**
     * @param  array<string, mixed>  $entry  A row that has passed `rules()`.
     */
    public static function toGiftData(array $entry, GiftBatch $batch, ?User $recordedBy = null): GiftData
    {
        $method = $batch->default_payment_method;

        return new GiftData(
            donor: Constituent::query()->whereKey($entry['donor_id'])->firstOrFail(),
            giftDate: (string) $entry['gift_date'],
            amountCents: app(MoneyService::class)->toCents((string) $entry['amount']),
            paymentMethod: $method,
            designations: [new DesignationData(
                Fund::query()->whereKey($entry['fund_id'])->firstOrFail(),
                campaign: blank($entry['campaign_id'] ?? null) ? null : Campaign::query()->whereKey($entry['campaign_id'])->firstOrFail(),
            )],
            currency: $batch->currency,
            checkNumber: $method === PaymentMethod::Check && filled($entry['check_number'] ?? null)
                ? trim((string) $entry['check_number'])
                : null,
            batch: $batch,
            recordedBy: $recordedBy,
        );
    }

    /**
     * The values that open the full gift form from a row that is being keyed.
     *
     * @param  array<string, mixed>  $entry
     * @return array<string, mixed>
     */
    public static function toGiftForm(array $entry, GiftBatch $batch): array
    {
        $money = app(MoneyService::class);
        $typed = (string) ($entry['amount'] ?? '');

        return [
            'donor_id' => $entry['donor_id'] ?? null,
            'amount' => $money->isValid($typed) ? $money->toCents($typed) : null,
            'gift_date' => $entry['gift_date'] ?? ($batch->deposit_date ?? today())->toDateString(),
            'payment_method' => $batch->default_payment_method,
            'check_number' => filled($entry['check_number'] ?? null) ? (string) $entry['check_number'] : null,
            'fund_id' => $entry['fund_id'] ?? null,
            'campaign_id' => $entry['campaign_id'] ?? null,
        ];
    }
}
