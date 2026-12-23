<?php

declare(strict_types=1);

namespace DonorOS\Givebutter\Mapping;

use App\Services\Money\MoneyService;

/**
 * A Givebutter transaction as a gift row, with its refund after it.
 *
 * The gift is the transaction's `amount`, which Givebutter's help center
 * describes as what the donor chose to give. Nothing is ever added to it.
 * The API gives the fee a donor covered beside the amount, and its reference
 * does not say whether the amount holds it, so the fee is counted and not
 * added: a gift is never recorded for more than the donor gave. A tip to
 * Givebutter is no part of a gift, and is taken off an amount whose lines
 * show that it holds one.
 *
 * A transaction may hold tickets and other items beside a donation. When
 * Givebutter gives the value of what the donor received, the gift comes in
 * whole with that value. When it does not, only the donation comes in, and
 * what was bought is left out and counted.
 *
 * Givebutter names one fund for a transaction and none for its items, so a
 * gift is never split.
 */
final readonly class GiftRows
{
    /**
     * @var list<string>
     */
    public const array FIELDS = [
        'legacy_gift_id', 'constituent_legacy_id', 'first_name', 'last_name', 'amount', 'currency', 'gift_date', 'payment_method',
        'check_number', 'fund_legacy_id', 'campaign_legacy_id', 'memo', 'asset_description', 'fair_market_value', 'tax_deductible',
        'refund_of_legacy_gift_id',
    ];

    public const string UNKNOWN_STATUS = 'transactions with a status this source does not know';

    public const string NOTHING_PAID = 'transactions for nothing, such as free tickets';

    public const string ONLY_PURCHASES = 'transactions that are only purchases, such as tickets';

    public const string PURCHASES_BESIDE = 'purchases made with a donation, left out of the gift';

    public const string TIPS = 'tips to Givebutter, left out of the gift';

    public const string UNCLEAR_ITEMS = 'transactions whose items do not say how much was a donation';

    public const string COVERED_FEES = 'fees donors covered, not added to the gift\'s amount';

    public const string FUNDRAISERS = 'credits to a fundraiser, whom Givebutter does not name as a contact';

    /**
     * The statuses of money that did not arrive, and what each is counted as.
     */
    private const array NOT_RECEIVED = [
        'authorized' => 'payments not yet received',
        'canceled' => 'canceled payments',
        'failed' => 'failed payments',
    ];

    /**
     * Givebutter's payment methods, as DonorOS's. Any other is recorded as
     * other. A card reader and a digital wallet both charge a card.
     */
    private const array METHODS = [
        'ach' => 'ach',
        'card' => 'card',
        'cash' => 'cash',
        'check' => 'check',
        'digital_wallet' => 'card',
        'donor_advised_fund' => 'daf',
        'terminal' => 'card',
        'stock' => 'stock',
        'in-kind' => 'in_kind',
        'property' => 'in_kind',
    ];

    /**
     * What was given, for a gift that was not money, when there is no more to say of it.
     */
    private const array ASSETS = [
        'stock' => 'Stock',
        'in-kind' => 'Given in kind',
        'property' => 'Property',
    ];

    /**
     * Lines of a transaction that are neither a donation nor something bought.
     */
    private const array CHARGES = ['fee', 'tip'];

    /**
     * The longest check number DonorOS keeps.
     */
    private const int LONGEST_CHECK_NUMBER = 32;

    public function __construct(private MoneyService $money) {}

    public function map(Record $transaction): Mapped
    {
        $payments = $transaction->records('transactions');
        $refunded = array_values(array_filter($payments, $this->wasRefunded(...)));
        $status = mb_strtolower($transaction->text('status'));

        // Money that was sent back was received first, whatever the status says now.
        if ($status !== 'succeeded' && $refunded === []) {
            return Mapped::leftOut(self::NOT_RECEIVED[$status] ?? self::UNKNOWN_STATUS);
        }

        $given = $this->given($transaction, $payments);

        if (is_string($given)) {
            return Mapped::leftOut($given);
        }

        $leftOut = $given['leftOut'];

        if (($this->cents($transaction->text('fee_covered')) ?? 0) > 0) {
            $leftOut[self::COVERED_FEES] = 1;
        }

        if ($transaction->text('member_id') !== '') {
            $leftOut[self::FUNDRAISERS] = 1;
        }

        $id = $transaction->id('id');
        $donor = $transaction->id('contact_id');
        $timezone = $transaction->text('timezone');
        $givenOn = $transaction->day('transacted_at', $timezone);

        $rows = [[
            'legacy_gift_id' => $id,
            'constituent_legacy_id' => $donor,
            // With no contact the row is set aside, and says who gave as far as Givebutter does.
            ...($donor === '' ? $this->nameGiven($transaction) : []),
            'amount' => $given['amount'],
            'currency' => $transaction->text('currency'),
            'gift_date' => $givenOn,
            ...$this->howItWasPaid($transaction),
            'fund_legacy_id' => $transaction->id('fund_id'),
            'campaign_legacy_id' => $transaction->id('campaign_id'),
            'fair_market_value' => $given['benefits'],
            'tax_deductible' => $given['deductible'],
        ]];

        if ($refunded !== []) {
            $refundedOn = max(array_map(fn (Record $payment): string => $payment->day('refunded_at', $timezone), $refunded));

            $rows[] = [
                'legacy_gift_id' => 'R-'.$id,
                'constituent_legacy_id' => $donor,
                // Givebutter does not say how much was sent back. All of it was, unless only some of the payments were: then the row has no amount, and is set aside.
                'amount' => count($refunded) === count($payments) ? '-'.$given['amount'] : '',
                'currency' => $transaction->text('currency'),
                // A refund on the day of its gift is never dated the day before it by a time zone.
                'gift_date' => $refundedOn === '' ? '' : max($refundedOn, $givenOn),
                'refund_of_legacy_gift_id' => $id,
            ];
        }

        return new Mapped($rows, $leftOut);
    }

    /**
     * What of a transaction is the gift: its amount, the value of what the
     * donor received, and what is tax-deductible, as far as Givebutter says.
     * When no gift can be made of it, the reason it is counted under.
     *
     * @param  list<Record>  $payments
     * @return array{amount: string, benefits: string, deductible: string, leftOut: array<string, int>}|string
     */
    private function given(Record $transaction, array $payments): array|string
    {
        $amount = $transaction->text('amount');
        $cents = $this->cents($amount);

        if ($cents === null) {
            // Not an amount: the check sets the row aside and says so.
            return ['amount' => $amount, 'benefits' => '', 'deductible' => '', 'leftOut' => []];
        }

        if ($cents === 0) {
            return self::NOTHING_PAID;
        }

        // Of a gift that was not money, the fair market value may be that of what was given, and not of what the donor received.
        $isAsset = isset(self::ASSETS[mb_strtolower($transaction->text('method'))]);
        $benefits = $isAsset ? 0 : $this->cents($transaction->text('fair_market_value_amount')) ?? 0;
        $leftOut = [];
        $items = array_merge([], ...array_map(fn (Record $payment): array => $payment->records('line_items'), $payments));

        $tips = $this->totalOf(array_filter($items, $this->isTip(...)));
        $others = $this->totalOf(array_filter($items, fn (Record $item): bool => ! $this->isTip($item)));

        // Lines that come to less than the amount show that it holds the tip.
        if ($tips !== 0 && ($tips === null || $others === null || $others < $cents)) {
            $given = $tips === null || $others === null ? 0 : min($others, $cents - $tips);

            if ($given <= 0) {
                return self::UNCLEAR_ITEMS;
            }

            [$amount, $cents, $leftOut] = [$this->money->toDecimal($given), $given, [self::TIPS => 1]];
        }

        // A value of nothing beside a purchase is taken for one nobody set, and a value of all that was paid for a purchase.
        if (array_any($items, $this->isPurchase(...)) && ($benefits === 0 || $benefits >= $cents)) {
            $donated = $this->totalOf(array_filter($items, $this->isDonation(...)));

            if ($donated === 0) {
                return self::ONLY_PURCHASES;
            }

            if ($donated === null || $donated > $cents) {
                return self::UNCLEAR_ITEMS;
            }

            [$amount, $cents, $benefits] = [$this->money->toDecimal($donated), $donated, 0];
            $leftOut[self::PURCHASES_BESIDE] = 1;
        }

        // DonorOS keeps no more benefit than was given.
        $benefits = min($benefits, $cents);
        $deductible = $this->cents($transaction->text('tax_deductible_amount'));

        return [
            'amount' => $amount,
            'benefits' => $benefits > 0 ? $this->money->toDecimal($benefits) : '',
            // Givebutter's own figure, when it fits what is recorded. DonorOS works it out otherwise, from the amount and the benefits.
            'deductible' => $deductible !== null && $deductible <= $cents - $benefits ? $this->money->toDecimal($deductible) : '',
            'leftOut' => $leftOut,
        ];
    }

    /**
     * How it was paid, what was given when it was not money, and the note
     * staff kept on it.
     *
     * @return array{payment_method: string, check_number: string, asset_description: string, memo: string}
     */
    private function howItWasPaid(Record $transaction): array
    {
        $method = mb_strtolower($transaction->text('method'));
        $note = $transaction->text('internal_note');
        $checkNumber = $method === 'check' ? $transaction->text('check_number') : '';
        $isTooLong = mb_strlen($checkNumber) > self::LONGEST_CHECK_NUMBER;
        $asset = self::ASSETS[$method] ?? '';

        return [
            'payment_method' => self::METHODS[$method] ?? 'other',
            'check_number' => $isTooLong ? '' : $checkNumber,
            'asset_description' => $asset !== '' && $note !== '' ? "{$asset}: {$note}" : $asset,
            'memo' => trim($note.($isTooLong ? "\n\nCheck number: {$checkNumber}" : '')),
        ];
    }

    /**
     * @return array{first_name: string, last_name: string}
     */
    private function nameGiven(Record $transaction): array
    {
        $first = $transaction->text('first_name');
        $last = $transaction->text('last_name');
        $company = $transaction->text('company_name') !== '' ? $transaction->text('company_name') : $transaction->text('company');

        return ['first_name' => $first, 'last_name' => $first === '' && $last === '' ? $company : $last];
    }

    private function wasRefunded(Record $payment): bool
    {
        return $payment->isYes('refunded') || $payment->text('refunded_at') !== '';
    }

    private function isDonation(Record $item): bool
    {
        return in_array('donation', $this->kindsOf($item), true);
    }

    private function isTip(Record $item): bool
    {
        return in_array('tip', $this->kindsOf($item), true);
    }

    /**
     * Whether a line is something bought, such as a ticket or an auction
     * item. One that cost nothing is not.
     */
    private function isPurchase(Record $item): bool
    {
        return ! $this->isDonation($item)
            && array_intersect(self::CHARGES, $this->kindsOf($item)) === []
            && $this->cents($item->text('total')) !== 0;
    }

    /**
     * @return array{string, string}
     */
    private function kindsOf(Record $item): array
    {
        return [mb_strtolower($item->text('type')), mb_strtolower($item->text('subtype'))];
    }

    /**
     * What lines come to, or null when one of them has no amount.
     *
     * @param  array<Record>  $items
     */
    private function totalOf(array $items): ?int
    {
        $total = 0;

        foreach ($items as $item) {
            $cents = $this->cents($item->text('total'));

            if ($cents === null) {
                return null;
            }

            $total += $cents;
        }

        return $total;
    }

    /**
     * An amount in cents, or null when the text is not one.
     */
    private function cents(string $amount): ?int
    {
        return $this->money->isValid($amount) ? $this->money->toCents($amount) : null;
    }
}
