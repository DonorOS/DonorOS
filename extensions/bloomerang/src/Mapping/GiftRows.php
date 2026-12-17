<?php

declare(strict_types=1);

namespace DonorOS\Bloomerang\Mapping;

use App\Services\Money\MoneyService;

/**
 * A Bloomerang transaction as gift rows.
 *
 * A transaction is a row for each of its designations that is money given:
 * a donation, a pledge payment, or a recurring donation payment. The rows
 * share the transaction's ID, and DonorOS records them as one gift split
 * between funds. A pledge or a recurring donation schedule is not money
 * given, and is left out. Each refund of the transaction follows it, as a
 * row of its own.
 *
 * A designation's soft credit comes with it. DonorOS keeps one to a
 * designation and none to the gift's own donor, so any other is left out
 * and counted.
 */
final readonly class GiftRows
{
    /**
     * @var list<string>
     */
    public const array FIELDS = [
        'legacy_gift_id', 'constituent_legacy_id', 'amount', 'gift_date', 'payment_method', 'check_number', 'fund_legacy_id',
        'campaign_legacy_id', 'memo', 'asset_description', 'fair_market_value', 'acknowledged', 'soft_credit_legacy_id',
        'soft_credit_amount', 'refund_of_legacy_gift_id',
    ];

    public const string SCHEDULES = 'pledges and recurring gift schedules';

    public const string FURTHER_SOFT_CREDITS = 'soft credits beyond the first on a designation';

    public const string OWN_SOFT_CREDITS = 'soft credits to the gift\'s own donor';

    /**
     * The kinds of designation that are money given.
     */
    private const array GIVEN = ['Donation', 'PledgePayment', 'RecurringDonationPayment'];

    /**
     * Bloomerang's methods, as DonorOS's payment methods. Any other is
     * recorded as other.
     */
    private const array METHODS = [
        'Cash' => 'cash',
        'Check' => 'check',
        'CreditCard' => 'card',
        'ApplePay' => 'card',
        'GooglePay' => 'card',
        'Eft' => 'ach',
        'InKind' => 'in_kind',
    ];

    public function __construct(private MoneyService $money) {}

    /**
     * @param  array<string, Record>  $softCredits  The soft credits read for this page, by their IDs.
     * @param  list<Record>  $refunds  The refunds of this transaction.
     */
    public function map(Record $transaction, array $softCredits, array $refunds): Mapped
    {
        $designations = $transaction->records('Designations');
        $given = array_values(array_filter($designations, fn (Record $designation): bool => in_array($designation->text('Type') !== '' ? $designation->text('Type') : 'Donation', self::GIVEN, true)));

        if ($given === []) {
            return Mapped::leftOut(self::SCHEDULES);
        }

        $leftOut = count($given) < count($designations) ? [self::SCHEDULES => 1] : [];
        $donor = $transaction->id('AccountId');
        $method = self::METHODS[$transaction->text('Method')] ?? 'other';
        $memo = array_values(array_filter(array_map(fn (Record $designation): string => $designation->text('Note'), $given), fn (string $note): bool => $note !== ''))[0] ?? '';
        $acknowledged = array_any($given, fn (Record $designation): bool => in_array($designation->text('AcknowledgementStatus'), ['Yes', 'DoNotAcknowledge'], true));

        $common = [
            'legacy_gift_id' => $transaction->id('Id'),
            'constituent_legacy_id' => $donor,
            'gift_date' => $transaction->date('Date'),
            'payment_method' => $method,
            'check_number' => $method === 'check' ? $transaction->text('CheckNumber') : '',
            'asset_description' => $method === 'in_kind' ? $this->description($transaction) : '',
            'acknowledged' => $acknowledged ? 'yes' : '',
        ];

        $rows = [];

        foreach ($given as $index => $designation) {
            [$softCredit, $counted] = $this->softCreditOf($designation, $softCredits, $donor);

            foreach ($counted as $what => $count) {
                $leftOut[$what] = ($leftOut[$what] ?? 0) + $count;
            }

            $rows[] = [
                ...$common,
                'amount' => $designation->text('Amount'),
                'fund_legacy_id' => $designation->record('Fund')?->id('Id') ?? '',
                'campaign_legacy_id' => $designation->record('Campaign')?->id('Id') ?? '',
                // The first part carries the gift's memo, as DonorOS keeps that one.
                'memo' => $index === 0 ? $memo : '',
                // What a donor received in return is what Bloomerang holds is not deductible.
                'fair_market_value' => $this->isMoreThanNothing($designation->text('NonDeductibleAmount')) ? $designation->text('NonDeductibleAmount') : '',
                'soft_credit_legacy_id' => $softCredit?->id('AccountId') ?? '',
                'soft_credit_amount' => $softCredit?->text('Amount') ?? '',
            ];
        }

        foreach ($refunds as $refund) {
            $amount = ltrim($refund->text('Amount'), '-');

            if (! $this->isMoreThanNothing($amount)) {
                continue;
            }

            $rows[] = [
                'legacy_gift_id' => 'R-'.$refund->id('Id'),
                'constituent_legacy_id' => $donor,
                'amount' => '-'.$amount,
                'gift_date' => $refund->date('Date'),
                'memo' => $refund->text('Note'),
                'refund_of_legacy_gift_id' => $transaction->id('Id'),
            ];
        }

        return new Mapped($rows, $leftOut);
    }

    /**
     * The IDs of the soft credits a page of transactions names.
     *
     * @param  list<Record>  $transactions
     * @return list<string>
     */
    public static function softCreditIds(array $transactions): array
    {
        $ids = [];

        foreach ($transactions as $transaction) {
            foreach ($transaction->records('Designations') as $designation) {
                $ids = [...$ids, ...$designation->ids('SoftCreditIds')];
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * The first soft credit of a designation to someone other than the
     * donor, and what the rest come to.
     *
     * @param  array<string, Record>  $softCredits
     * @return array{0: Record|null, 1: array<string, int>}
     */
    private function softCreditOf(Record $designation, array $softCredits, string $donor): array
    {
        $found = array_values(array_filter(array_map(fn (string $id): ?Record => $softCredits[$id] ?? null, $designation->ids('SoftCreditIds'))));
        $others = array_values(array_filter($found, fn (Record $softCredit): bool => $softCredit->id('AccountId') !== $donor));
        $counted = array_filter([
            self::OWN_SOFT_CREDITS => count($found) - count($others),
            self::FURTHER_SOFT_CREDITS => max(0, count($others) - 1),
        ]);

        return [$others[0] ?? null, $counted];
    }

    private function description(Record $transaction): string
    {
        return match (true) {
            $transaction->text('InKindDescription') !== '' => $transaction->text('InKindDescription'),
            $transaction->text('InKindType') !== '' => $transaction->text('InKindType'),
            default => 'Given in kind',
        };
    }

    private function isMoreThanNothing(string $amount): bool
    {
        return $this->money->isValid($amount) && $this->money->toCents($amount) > 0;
    }
}
