<?php

declare(strict_types=1);

namespace DonorOS\NeonCrm\Mapping;

use App\Services\Money\MoneyService;

/**
 * The payments of a Neon CRM donation, or one toward a pledge, as gifts.
 *
 * A gift is money received, and in Neon CRM that is a payment. A donation
 * nearly always has one, and is one gift under the donation's own ID. One
 * paid in several payments is a gift for each: the payment with the lowest
 * ID keeps the donation's, and each other takes the donation's ID and its
 * own. A payment toward a pledge is a gift under its own ID, which Neon CRM
 * numbers with its donations. The pledge itself is a promise, and is not
 * money received.
 *
 * Neon CRM says that a payment was refunded, or lost to a dispute, and not
 * when. One refunded in full came to nothing, so it is left out and
 * counted. One refunded in part does not say how much was kept, so it is
 * handed over with an amount no one can read as one: DonorOS sets it aside
 * with those words, for staff to record by hand. So is a payment whose
 * standing and its donation's contradict each other.
 */
final readonly class GiftRows
{
    /**
     * @var list<string>
     */
    public const array FIELDS = [
        'legacy_gift_id', 'constituent_legacy_id', 'amount', 'gift_date', 'payment_method', 'check_number', 'fund_legacy_id',
        'campaign_legacy_id', 'memo', 'asset_description', 'fair_market_value', 'anonymous', 'soft_credit_legacy_id', 'soft_credit_amount',
    ];

    public const string REFUNDED = 'payments refunded in full or lost to a dispute';

    public const string NOT_RECEIVED = 'payments not received: pending, scheduled, failed, or canceled';

    public const string NOTHING = 'donations with an amount of zero';

    public const string OWN_SOFT_CREDITS = 'soft credits to the gift\'s own donor';

    public const string FURTHER_SOFT_CREDITS = 'soft credits beyond the one DonorOS keeps, or for more than the gift';

    private const string RECEIVED = 'received';

    /**
     * What each standing of a payment makes it: received, or left out as
     * what it says. Any other standing is one this source does not know.
     */
    private const array PAYMENTS = [
        'Succeeded' => self::RECEIVED,
        'Refunded' => self::REFUNDED,
        'Dispute_Lost' => self::REFUNDED,
        'Pending' => self::NOT_RECEIVED,
        'Processing' => self::NOT_RECEIVED,
        'Failed' => self::NOT_RECEIVED,
        'Error' => self::NOT_RECEIVED,
        'Scheduled' => self::NOT_RECEIVED,
        'Canceled' => self::NOT_RECEIVED,
        'Deferred' => self::NOT_RECEIVED,
        'Held_for_Review' => self::NOT_RECEIVED,
    ];

    /**
     * The standings of a donation that contradict a payment received.
     */
    private const array CONTRADICTIONS = ['Refunded', 'Canceled', 'Failed'];

    private const int LONGEST_CHECK_NUMBER = 32;

    public function __construct(private MoneyService $money) {}

    /**
     * @param  string  $donor  The ID of the account that gave it.
     * @param  array<string, string>  $methods  The payment method of each tender, by its ID.
     * @param  list<SoftCredit>  $credits  The soft credits on the donation.
     */
    public function donation(Record $donation, string $donor, array $methods, array $credits): Mapped
    {
        $id = $donation->id('id');
        $payments = $donation->records('payments');

        usort($payments, fn (Record $a, Record $b): int => (int) $a->id('id') <=> (int) $b->id('id'));

        if ($payments === []) {
            // A donation that says nothing of how it was paid stands or falls by its own status.
            return $this->rows($donation, $donation, $donor, $credits, [new PaymentPart(
                id: $id,
                payment: new Record([]),
                outcome: $this->outcome($donation->text('status'), ''),
                amount: $donation->text('amount'),
                date: $donation->date('date'),
                method: 'other',
            )]);
        }

        $status = $donation->text('status');
        $outcomes = array_map(fn (Record $payment): string => $this->outcome($payment->text('paymentStatus') !== '' ? $payment->text('paymentStatus') : $status, $status), $payments);
        $received = count(array_keys($outcomes, self::RECEIVED, true));

        return $this->rows($donation, $donation, $donor, $credits, array_map(fn (Record $payment, int $index): PaymentPart => new PaymentPart(
            // Rows that share an ID would be taken for the parts of one gift, so a payment without one is told apart by its place.
            id: $index === 0 ? $id : $id.'-'.($payment->text('id') !== '' ? $payment->text('id') : 'payment-'.($index + 1)),
            payment: $payment,
            outcome: $outcomes[$index],
            amount: $payment->text('amount') === '' && count($payments) === 1 ? $donation->text('amount') : $payment->text('amount'),
            // The donation's date is the gift's, unless it came in several payments, each on a day of its own.
            date: $received > 1 && $payment->date('receivedDate') !== '' ? $payment->date('receivedDate') : $donation->date('date'),
            method: Tenders::method($payment, $methods),
        ), $payments, array_keys($payments)));
    }

    /**
     * @param  array<string, string>  $methods  The payment method of each tender, by its ID.
     * @param  list<SoftCredit>  $credits  The soft credits on the pledge payment.
     */
    public function pledgePayment(Record $pledge, Record $pledgePayment, string $donor, array $methods, array $credits): Mapped
    {
        $payment = $pledgePayment->record('payment') ?? new Record([]);

        return $this->rows($pledge, $pledgePayment, $donor, $credits, [new PaymentPart(
            id: $pledgePayment->id('id'),
            payment: $payment,
            outcome: $this->outcome($payment->text('paymentStatus'), ''),
            amount: $payment->text('amount'),
            date: $pledgePayment->date('date') !== '' ? $pledgePayment->date('date') : $payment->date('receivedDate'),
            method: Tenders::method($payment, $methods),
        )]);
    }

    /**
     * @param  Record  $gift  The donation, or the pledge, which says where the money goes.
     * @param  Record  $paid  The donation, or the pledge payment, which says what the donor received in return.
     * @param  list<SoftCredit>  $credits
     * @param  list<PaymentPart>  $parts
     */
    private function rows(Record $gift, Record $paid, string $donor, array $credits, array $parts): Mapped
    {
        $rows = [];
        $leftOut = [];
        $benefitCents = $this->benefitCents($paid);
        $others = array_values(array_filter($credits, fn (SoftCredit $credit): bool => $credit->recipient !== $donor));

        foreach ($parts as $part) {
            $amount = $part->method === 'in_kind' && $this->isNothing($part->amount) ? $this->valueInKind($part) : $part->amount;

            $what = match (true) {
                in_array($part->outcome, [self::REFUNDED, self::NOT_RECEIVED], true) => $part->outcome,
                $this->isNothing($amount) => self::NOTHING,
                default => null,
            };

            if ($what !== null) {
                $leftOut[$what] = ($leftOut[$what] ?? 0) + 1;

                continue;
            }

            $cents = $this->cents($amount);
            $benefit = min($benefitCents, $cents);
            $benefitCents -= $benefit;
            $creditIndex = array_find_key($others, fn (SoftCredit $credit): bool => $this->cents($credit->amount) > 0 && $this->cents($credit->amount) <= $cents);
            $credit = $creditIndex === null ? null : $others[$creditIndex];
            unset($others[$creditIndex ?? -1]);

            $rows[] = [
                'legacy_gift_id' => $part->id,
                'constituent_legacy_id' => $donor,
                'amount' => $part->outcome === self::RECEIVED ? $amount : ltrim("{$amount}, {$part->outcome}", ', '),
                'gift_date' => $part->date,
                'payment_method' => $part->method,
                'check_number' => $part->method === 'check' ? $this->checkNumber($part->payment) : '',
                'fund_legacy_id' => $gift->idOf('fund'),
                'campaign_legacy_id' => $gift->idOf('campaign'),
                'memo' => $this->memo($gift, $part->payment),
                'asset_description' => in_array($part->method, ['in_kind', 'stock'], true) ? $this->description($part) : '',
                'fair_market_value' => $benefit > 0 ? $this->money->toDecimal($benefit) : '',
                // A donor who hides only the amount is still named.
                'anonymous' => $gift->text('anonymousType') === 'DonorNameAnonymous' ? 'yes' : '',
                'soft_credit_legacy_id' => $credit->recipient ?? '',
                'soft_credit_amount' => $credit->amount ?? '',
            ];
        }

        if ($rows !== []) {
            $leftOut[self::OWN_SOFT_CREDITS] = count(array_filter($credits, fn (SoftCredit $credit): bool => $credit->recipient === $donor));
            $leftOut[self::FURTHER_SOFT_CREDITS] = count($others);
        }

        return new Mapped($rows, $leftOut);
    }

    /**
     * What a payment's standing makes it: received, left out as one of the
     * descriptions above, or, in a few words, why it cannot be told.
     *
     * @param  string  $donation  The standing of its donation. Blank when it has none.
     */
    private function outcome(string $payment, string $donation): string
    {
        $outcome = self::PAYMENTS[$payment] ?? match ($payment) {
            'Partially_Refunded' => 'partly refunded',
            '' => 'with no payment status',
            default => 'with a payment status DonorOS does not know',
        };

        return $outcome === self::RECEIVED && in_array($donation, self::CONTRADICTIONS, true)
            ? 'received for a donation marked '.strtolower($donation)
            : $outcome;
    }

    /**
     * What the donor received in return, in cents: what Neon CRM holds is
     * not deductible, or in Canada the advantage.
     */
    private function benefitCents(Record $paid): int
    {
        $cents = $this->cents($paid->record('taxDeductibleInfo')?->text('nonDeductibleAmount') ?? '');

        return $cents > 0 ? $cents : $this->cents($paid->record('craInfo')?->text('advantageAmount') ?? '');
    }

    private function valueInKind(PaymentPart $part): string
    {
        return $part->payment->record('inKind')?->text('fairMarketValue') ?? $part->amount;
    }

    /**
     * What was given, when it was not money.
     */
    private function description(PaymentPart $part): string
    {
        $description = $part->payment->record('inKind')?->text('nccDescription') ?? '';

        return match (true) {
            $description !== '' => $description,
            $part->payment->text('note') !== '' => $part->payment->text('note'),
            $part->method === 'stock' => 'Stock, not described in Neon CRM',
            default => 'Given in kind, not described in Neon CRM',
        };
    }

    /**
     * The payment's note, and what DonorOS has no field of an import for.
     */
    private function memo(Record $gift, Record $payment): string
    {
        $purpose = $gift->nameOf('purpose');
        $honored = $gift->record('tribute')?->text('name') ?? '';
        $kind = $gift->record('tribute')?->text('type') === 'Memory' ? 'memory' : 'honor';

        return implode("\n", array_filter([
            $payment->text('note'),
            $purpose === '' ? '' : "Purpose: {$purpose}.",
            $honored === '' ? '' : "In {$kind} of {$honored}.",
        ], fn (string $line): bool => $line !== ''));
    }

    /**
     * Only the check's number is read. Neon CRM keeps the bank's details
     * beside it, and none of them is.
     */
    private function checkNumber(Record $payment): string
    {
        $number = $payment->record('check')?->text('checkNumber') ?? '';

        return mb_strlen($number) > self::LONGEST_CHECK_NUMBER ? '' : $number;
    }

    private function isNothing(string $amount): bool
    {
        return $this->money->isValid($amount) && $this->money->toCents($amount) === 0;
    }

    /**
     * An amount in cents, and nothing for text that is not one, which
     * DonorOS says when it checks the row.
     */
    private function cents(string $amount): int
    {
        return $this->money->isValid($amount) ? $this->money->toCents($amount) : 0;
    }
}
