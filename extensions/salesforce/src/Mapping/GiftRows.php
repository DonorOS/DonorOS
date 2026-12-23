<?php

declare(strict_types=1);

namespace DonorOS\Salesforce\Mapping;

/**
 * An opportunity as gift rows: the money that was received, and nothing
 * else.
 *
 * Where an opportunity has payments, those that are paid and not written
 * off are the money. Where it has none, a won opportunity's own amount is,
 * on its close date. An opportunity with nothing received is a pledge, a
 * prospect, or a lost one, and is left out and counted.
 *
 * Each payment is a gift of its own, with the payment's ID. A donation that
 * has no payments is one gift, with the opportunity's. A payment that
 * refunds another follows it, as a refund.
 *
 * A gift is a row for each fund it went to, all with the gift's ID, and
 * always adds up to the money received: what no fund was given is a row
 * with no fund.
 */
final readonly class GiftRows
{
    /**
     * @var list<string>
     */
    public const array FIELDS = [
        'legacy_gift_id', 'constituent_legacy_id', 'amount', 'currency', 'gift_date', 'payment_method', 'check_number', 'fund_legacy_id',
        'campaign_legacy_id', 'memo', 'asset_description', 'acknowledged', 'soft_credit_legacy_id', 'soft_credit_amount',
        'soft_credit_type', 'refund_of_legacy_gift_id',
    ];

    /**
     * @var list<string>
     */
    public const array COLUMNS = [
        'Id', 'Amount', 'CloseDate', 'IsWon', 'CampaignId', 'Description', 'AccountId',
        'Account.npe01__SYSTEMIsIndividual__c', 'Account.npe01__SYSTEM_AccountType__c', 'Account.npe01__One2OneContact__c',
        'npsp__Primary_Contact__c', 'npsp__Acknowledgment_Status__c', 'npsp__Acknowledgment_Date__c',
        'npsp__In_Kind_Type__c', 'npsp__In_Kind_Description__c',
    ];

    /**
     * Columns that only some organizations have: a currency for each
     * record, where more than one is in use.
     *
     * @var list<string>
     */
    public const array OPTIONAL = ['CurrencyIsoCode'];

    /**
     * What is read of a payment. A payment also holds the last digits of a
     * card or an account, which are never asked for.
     *
     * @var list<string>
     */
    public const array PAYMENT_COLUMNS = [
        'Id', 'npe01__Opportunity__c', 'npe01__Payment_Amount__c', 'npe01__Payment_Date__c', 'npe01__Paid__c', 'npe01__Written_Off__c',
        'npe01__Payment_Method__c', 'npe01__Check_Reference_Number__c', 'npsp__Payment_Acknowledgment_Status__c',
        'npsp__Payment_Acknowledged_Date__c', 'npsp__OriginalPayment__c', 'npsp__DebitType__c',
    ];

    public const string NOTHING_RECEIVED = 'pledges, prospects, and lost donations with nothing paid';

    public const string WON_AND_UNPAID = 'won donations with no payment marked as paid';

    public const string UNPAID = 'payments not paid, or written off';

    public const string NO_AMOUNT = 'donations and payments with no amount';

    public const string MISALLOCATED = 'donations and payments with allocations that do not fit their amount';

    public const string LONG_REFERENCES = 'check numbers longer than DonorOS keeps';

    /**
     * NPSP's payment methods, by their letters, as DonorOS's. Each
     * organization may add its own: any other is recorded as other.
     */
    private const array METHODS = [
        'cash' => 'cash',
        'check' => 'check',
        'cheque' => 'check',
        'creditcard' => 'card',
        'debitcard' => 'card',
        'card' => 'card',
        'ach' => 'ach',
        'eft' => 'ach',
        'echeck' => 'ach',
        'achecheck' => 'ach',
        'banktransfer' => 'ach',
        'directdebit' => 'ach',
        'wire' => 'ach',
        'wiretransfer' => 'ach',
        'daf' => 'daf',
        'donoradvisedfund' => 'daf',
        'stock' => 'stock',
        'stocks' => 'stock',
        'securities' => 'stock',
        'inkind' => 'in_kind',
        'giftinkind' => 'in_kind',
    ];

    /**
     * The longest check number an import keeps.
     */
    private const int LONGEST_CHECK_NUMBER = 32;

    public function __construct(
        private Amounts $amounts,
        private FundShares $funds,
        private SoftCredits $softCredits,
    ) {}

    /**
     * @param  list<Record>  $payments  Its payments.
     * @param  list<Record>  $allocations  Its allocations, and those of its payments.
     * @param  list<Record>  $roles  Its contact roles.
     * @param  list<Record>  $partialCredits
     * @param  list<Record>  $accountCredits
     */
    public function map(Record $opportunity, array $payments, array $allocations, array $roles, array $partialCredits, array $accountCredits): Mapped
    {
        $received = array_values(array_filter($payments, fn (Record $payment): bool => $payment->flag('npe01__Paid__c') === true && $payment->flag('npe01__Written_Off__c') !== true));
        $isWon = $opportunity->flag('IsWon') === true;

        if ($received === [] && ($payments !== [] || ! $isWon)) {
            return Mapped::leftOut($isWon ? self::WON_AND_UNPAID : self::NOTHING_RECEIVED);
        }

        $leftOut = [self::UNPAID => count($payments) - count($received)];
        $refunds = array_values(array_filter($received, $this->isRefund(...)));
        $gifts = $payments === []
            ? [$this->giftWithoutPayment($opportunity)]
            : $this->giftsOf($opportunity, array_values(array_filter($received, fn (Record $payment): bool => ! $this->isRefund($payment))));

        $rows = $this->rowsOf($opportunity, $gifts, $allocations, $roles, $partialCredits, $accountCredits, $leftOut);

        foreach ($this->inOrder($refunds) as $refund) {
            $amount = ltrim($refund->text('npe01__Payment_Amount__c'), '-');
            $cents = $this->amounts->cents($amount);

            if ($amount === '' || $cents === 0) {
                $leftOut[self::NO_AMOUNT] = ($leftOut[self::NO_AMOUNT] ?? 0) + 1;

                continue;
            }

            $rows[] = [
                'legacy_gift_id' => $refund->id('Id'),
                'constituent_legacy_id' => $this->donor($opportunity, $roles),
                'amount' => '-'.($cents === null ? $amount : $this->amounts->text($cents)),
                'currency' => $opportunity->text('CurrencyIsoCode'),
                'gift_date' => $refund->date('npe01__Payment_Date__c'),
                'memo' => $refund->text('npsp__DebitType__c'),
                // The gift its original payment became. A refund that names no payment is set aside by the check: its gift is never guessed at.
                'refund_of_legacy_gift_id' => $refund->id('npsp__OriginalPayment__c'),
            ];
        }

        return new Mapped($rows, array_filter($leftOut));
    }

    /**
     * Who gave it. NPSP attributes a person's donation to its primary
     * contact, and an organization's to its account. A person's donation
     * that names no contact goes to the one its account names as primary,
     * and with none there either, to the account, which is no constituent:
     * the check then sets it aside.
     *
     * @param  list<Record>  $roles
     */
    private function donor(Record $opportunity, array $roles): string
    {
        $account = $opportunity->id('AccountId');

        if ($account !== '' && ! Accounts::isOfPeople($opportunity, 'Account.')) {
            return $account;
        }

        $named = [
            $opportunity->id('npsp__Primary_Contact__c'),
            array_find($roles, fn (Record $role): bool => $role->flag('IsPrimary') === true)?->id('ContactId') ?? '',
            $opportunity->id('Account.npe01__One2OneContact__c'),
        ];

        return array_find($named, fn (string $contact): bool => $contact !== '') ?? $account;
    }

    /**
     * A won opportunity that has no payments.
     *
     * @return array{id: string, payment: string, amount: string, date: string, method: string, check: string, acknowledged: bool}
     */
    private function giftWithoutPayment(Record $opportunity): array
    {
        return [
            'id' => $opportunity->id('Id'),
            'payment' => '',
            'amount' => $opportunity->text('Amount'),
            'date' => $opportunity->date('CloseDate'),
            'method' => $this->method($opportunity, ''),
            'check' => '',
            'acknowledged' => $this->isAcknowledged($opportunity, 'npsp__Acknowledgment_Status__c', 'npsp__Acknowledgment_Date__c'),
        ];
    }

    /**
     * A gift for each payment received, in order.
     *
     * @param  list<Record>  $payments
     * @return list<array{id: string, payment: string, amount: string, date: string, method: string, check: string, acknowledged: bool}>
     */
    private function giftsOf(Record $opportunity, array $payments): array
    {
        $amount = $this->amounts->cents($opportunity->text('Amount'));
        $isWhole = count($payments) === 1 && $amount !== null && $this->amounts->cents($payments[0]->text('npe01__Payment_Amount__c')) === $amount;

        return array_map(function (Record $payment) use ($opportunity, $isWhole): array {
            $method = $this->method($opportunity, $payment->text('npe01__Payment_Method__c'));
            $date = $payment->date('npe01__Payment_Date__c');

            return [
                // Always the payment's own ID, which stays the same whatever is paid later, so that no migration records its money twice.
                'id' => $payment->id('Id'),
                'payment' => $payment->id('Id'),
                'amount' => $payment->text('npe01__Payment_Amount__c'),
                // A payment that is the whole of a won donation, and has no date, was received when it closed.
                'date' => $date === '' && $isWhole && $opportunity->flag('IsWon') === true ? $opportunity->date('CloseDate') : $date,
                'method' => $method,
                'check' => $method === 'check' ? $payment->text('npe01__Check_Reference_Number__c') : '',
                'acknowledged' => $this->isAcknowledged($payment, 'npsp__Payment_Acknowledgment_Status__c', 'npsp__Payment_Acknowledged_Date__c')
                    || ($isWhole && $this->isAcknowledged($opportunity, 'npsp__Acknowledgment_Status__c', 'npsp__Acknowledgment_Date__c')),
            ];
        }, $this->inOrder($payments));
    }

    /**
     * The rows of an opportunity's gifts: one for each fund a gift went to.
     *
     * @param  list<array{id: string, payment: string, amount: string, date: string, method: string, check: string, acknowledged: bool}>  $gifts
     * @param  list<Record>  $allocations
     * @param  list<Record>  $roles
     * @param  list<Record>  $partialCredits
     * @param  list<Record>  $accountCredits
     * @param  array<string, int>  $leftOut
     * @return list<array<string, string>>
     */
    private function rowsOf(Record $opportunity, array $gifts, array $allocations, array $roles, array $partialCredits, array $accountCredits, array &$leftOut): array
    {
        $whole = max(0, $this->amounts->cents($opportunity->text('Amount')) ?? 0);
        $donor = $this->donor($opportunity, $roles);
        $count = function (string $what, int $more = 1) use (&$leftOut): void {
            $leftOut[$what] = ($leftOut[$what] ?? 0) + $more;
        };

        $left = $this->funds->of($whole, array_values(array_filter($allocations, fn (Record $allocation): bool => $allocation->id('npsp__Payment__c') === '')));

        if ($left === null) {
            $count(self::MISALLOCATED);
            $left = [FundShares::NONE => $whole];
        }

        [$credit, $creditsLeftOut] = $this->softCredits->choose(
            donor: $donor,
            primary: $donor === $opportunity->id('AccountId') ? $opportunity->id('npsp__Primary_Contact__c') : '',
            donationCents: $whole,
            roles: $roles,
            partial: $partialCredits,
            accounts: $accountCredits,
        );

        foreach ($creditsLeftOut as $what => $more) {
            $count($what, $more);
        }

        // What is left of a partial credit is taken from payment by payment, as a fund's part is.
        $creditLeft = $credit?->cents === null ? null : ['credited' => $credit->cents, FundShares::NONE => $whole - $credit->cents];
        $memo = $opportunity->text('Description');
        $rows = [];

        foreach ($gifts as $gift) {
            $cents = $this->amounts->cents($gift['amount']);

            if ($gift['amount'] === '' || $cents === 0) {
                $count(self::NO_AMOUNT);

                continue;
            }

            if (mb_strlen($gift['check']) > self::LONGEST_CHECK_NUMBER) {
                $count(self::LONG_REFERENCES);
                $gift['check'] = '';
            }

            $common = [
                'legacy_gift_id' => $gift['id'],
                'constituent_legacy_id' => $donor,
                'currency' => $opportunity->text('CurrencyIsoCode'),
                'gift_date' => $gift['date'],
                'payment_method' => $gift['method'],
                'check_number' => $gift['check'],
                'campaign_legacy_id' => $opportunity->id('CampaignId'),
                'asset_description' => $this->description($opportunity, $gift['method']),
                'acknowledged' => $gift['acknowledged'] ? 'yes' : '',
            ];

            // An amount that is no sum of money, or is less than nothing, is handed over as it is, for the check to set aside.
            if ($cents === null || $cents < 0) {
                $rows[] = [...$common, 'amount' => $gift['amount'], 'memo' => $memo];

                continue;
            }

            $own = $gift['payment'] === '' ? [] : array_values(array_filter($allocations, fn (Record $allocation): bool => $allocation->id('npsp__Payment__c') === $gift['payment']));
            $parts = $own === [] ? null : $this->funds->of($cents, $own);

            if ($own !== [] && $parts === null) {
                $count(self::MISALLOCATED);
                $parts = [FundShares::NONE => $cents];
            }

            $parts = array_filter($parts ?? $this->funds->take($cents, $left));
            $credited = $creditLeft === null ? null : Shares::of($this->funds->take($cents, $creditLeft)['credited'], array_values($parts));

            foreach (array_keys($parts) as $index => $fund) {
                $creditCents = $credited === null ? null : $credited[$index];

                $rows[] = [
                    ...$common,
                    'amount' => $this->amounts->text($parts[$fund]),
                    'fund_legacy_id' => (string) $fund,
                    // The first part carries the gift's memo, as DonorOS keeps that one.
                    'memo' => $index === 0 ? $memo : '',
                    // With no amount, the credit is the whole of the row.
                    ...($credit === null || $creditCents === 0 ? [] : [
                        'soft_credit_legacy_id' => $credit->constituent,
                        'soft_credit_amount' => $creditCents === null ? '' : $this->amounts->text($creditCents),
                        'soft_credit_type' => $credit->type,
                    ]),
                ];
            }
        }

        return $rows;
    }

    /**
     * Payments in the order they were made, and by their IDs within a day.
     *
     * @param  list<Record>  $payments
     * @return list<Record>
     */
    private function inOrder(array $payments): array
    {
        usort($payments, fn (Record $a, Record $b): int => [$a->date('npe01__Payment_Date__c'), $a->id('Id')] <=> [$b->date('npe01__Payment_Date__c'), $b->id('Id')]);

        return $payments;
    }

    /**
     * Whether a payment is money going back: it names the payment it
     * refunds, says it is a refund or a chargeback, or is less than nothing.
     */
    private function isRefund(Record $payment): bool
    {
        return $payment->id('npsp__OriginalPayment__c') !== ''
            || $payment->text('npsp__DebitType__c') !== ''
            || str_starts_with($payment->text('npe01__Payment_Amount__c'), '-');
    }

    private function method(Record $opportunity, string $method): string
    {
        return self::METHODS[(string) preg_replace('/[^a-z]/', '', mb_strtolower($method))]
            ?? ($opportunity->text('npsp__In_Kind_Type__c') !== '' ? 'in_kind' : 'other');
    }

    /**
     * What was given, for a gift of stock or in kind.
     */
    private function description(Record $opportunity, string $method): string
    {
        if ($method === 'stock') {
            return $opportunity->text('Description') !== '' ? $opportunity->text('Description') : 'Stock';
        }

        if ($method !== 'in_kind') {
            return '';
        }

        // NPSP keeps the description as formatted text.
        $html = (string) preg_replace('#<br\s*/?>|</(?:p|div|li)>#i', "\n", $opportunity->text('npsp__In_Kind_Description__c'));
        $text = trim(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5));

        return match (true) {
            $text !== '' => $text,
            $opportunity->text('npsp__In_Kind_Type__c') !== '' => $opportunity->text('npsp__In_Kind_Type__c'),
            default => 'Given in kind',
        };
    }

    private function isAcknowledged(Record $record, string $status, string $date): bool
    {
        return $record->text($status) === 'Acknowledged' || $record->date($date) !== '';
    }
}
