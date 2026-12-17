<?php

declare(strict_types=1);

namespace DonorOS\Virtuous\Mapping;

use App\Services\Money\MoneyService;

/**
 * A Virtuous gift as gift rows.
 *
 * A gift is a row for each project it was designated to, all with the
 * gift's ID, which DonorOS records as one gift split between funds. A gift
 * whose designations do not add up to its amount, or that has none, is one
 * row for its whole amount, so that what is imported adds up to what
 * Virtuous holds.
 *
 * A gift with a negative amount is a reversing transaction, and comes in
 * as a refund of the gift it names. One that does not name it is handed
 * over without one, and the check sets it aside: its gift is never guessed
 * at from its notes.
 */
final readonly class GiftRows
{
    /**
     * @var list<string>
     */
    public const array FIELDS = [
        'legacy_gift_id', 'constituent_legacy_id', 'amount', 'currency', 'gift_date', 'payment_method', 'fund_legacy_id',
        'campaign_legacy_id', 'memo', 'asset_description', 'tax_deductible', 'acknowledged', 'refund_of_legacy_gift_id',
    ];

    /**
     * Virtuous's gift types, by their letters, as DonorOS's payment methods.
     * Any other is recorded as other.
     */
    private const array METHODS = [
        'cash' => 'cash',
        'check' => 'check',
        'cheque' => 'check',
        'credit' => 'card',
        'creditcard' => 'card',
        'card' => 'card',
        'eft' => 'ach',
        'ach' => 'ach',
        'stock' => 'stock',
        'noncash' => 'in_kind',
        'inkind' => 'in_kind',
    ];

    public function __construct(private MoneyService $money) {}

    /**
     * @param  string  $donor  The legacy ID of the constituent who gave it.
     * @param  string  $campaignId  The campaign of the gift's segment, if it has one.
     */
    public function map(Record $gift, string $donor, string $campaignId): Mapped
    {
        $amount = $gift->text('amount');
        $shared = [
            'legacy_gift_id' => $gift->id('id'),
            'constituent_legacy_id' => $donor,
            'currency' => $gift->text('currencyCode'),
            'gift_date' => $gift->date('giftDate'),
            'memo' => $gift->text('notes'),
        ];

        if (str_starts_with($amount, '-')) {
            return new Mapped([[
                ...$shared,
                'amount' => $amount,
                'refund_of_legacy_gift_id' => $gift->id('reversedGiftId'),
            ]]);
        }

        $method = self::METHODS[(string) preg_replace('/[^a-z]/', '', mb_strtolower($gift->text('giftType')))] ?? 'other';

        $common = [
            ...$shared,
            'payment_method' => $method,
            'campaign_legacy_id' => $campaignId,
            'asset_description' => in_array($method, ['stock', 'in_kind'], true) ? $this->description($gift) : '',
            // A gift Virtuous holds is not deductible is recorded so. Otherwise DonorOS works it out.
            'tax_deductible' => $gift->flag('isTaxDeductible') === false ? '0' : '',
            'acknowledged' => $gift->date('receiptDate') !== '' ? 'yes' : '',
        ];

        $designations = $gift->records('giftDesignations');

        if ($designations === [] || ! $this->addsUp($designations, $amount)) {
            return new Mapped([[...$common, 'amount' => $amount, 'fund_legacy_id' => '']]);
        }

        return new Mapped(array_map(fn (Record $designation, int $index): array => [
            ...$common,
            'amount' => $designation->text('amountDesignated'),
            'fund_legacy_id' => $designation->id('projectId'),
            // The first part carries the gift's memo, as DonorOS keeps that one.
            'memo' => $index === 0 ? $common['memo'] : '',
        ], $designations, array_keys($designations)));
    }

    /**
     * What was given, for a gift of stock or of goods: the words Virtuous
     * holds for it, and its gift type when it holds none.
     */
    private function description(Record $gift): string
    {
        foreach (['inKindDescription', 'nonCashGiftType', 'notes', 'giftType'] as $key) {
            if ($gift->text($key) !== '') {
                return $gift->text($key);
            }
        }

        return '';
    }

    /**
     * @param  list<Record>  $designations
     */
    private function addsUp(array $designations, string $amount): bool
    {
        if (! $this->money->isValid($amount)) {
            return false;
        }

        $total = 0;

        foreach ($designations as $designation) {
            $designated = $designation->text('amountDesignated');

            if ($designation->id('projectId') === '' || ! $this->money->isValid($designated)) {
                return false;
            }

            $total += $this->money->toCents($designated);
        }

        return $total === $this->money->toCents($amount);
    }
}
