<?php

declare(strict_types=1);

namespace DonorOS\Salesforce\Mapping;

/**
 * The soft credits Salesforce records on a donation, and the one that
 * comes with it.
 *
 * NPSP records a soft credit in four ways: by naming a primary contact on
 * an organization's donation, by a contact role that gives one, by a
 * partial soft credit for a contact, and by an account soft credit. A
 * partial soft credit says how much a contact is credited, whatever other
 * way they are also credited. DonorOS takes one, and none to the donor, so
 * the first in that order comes over and the others are counted.
 */
final readonly class SoftCredits
{
    /**
     * @var list<string>
     */
    public const array ROLE_COLUMNS = ['Id', 'OpportunityId', 'ContactId', 'Role', 'IsPrimary'];

    /**
     * @var list<string>
     */
    public const array PARTIAL_COLUMNS = ['Id', 'npsp__Opportunity__c', 'npsp__Contact__c', 'npsp__Amount__c', 'npsp__Role_Name__c'];

    /**
     * @var list<string>
     */
    public const array ACCOUNT_COLUMNS = [
        'Id', 'npsp__Opportunity__c', 'npsp__Account__c', 'npsp__Amount__c',
        'npsp__Account__r.npe01__SYSTEMIsIndividual__c', 'npsp__Account__r.npe01__SYSTEM_AccountType__c',
    ];

    public const string FURTHER = 'soft credits beyond the first on a donation';

    public const string OWN = 'soft credits to the donor of the donation';

    public const string TOO_LARGE = 'soft credits for more than the donation';

    public const string INCOMPLETE = 'soft credits with no amount or no one to credit';

    public const string TO_HOUSEHOLDS = 'soft credits to a household and not a person';

    public const string OTHER_ROLES = 'contact roles that give no soft credit';

    /**
     * What a role says the credit is for, where DonorOS keeps that.
     */
    private const array TYPES = [
        'matched donor' => 'employer_match',
        'household member' => 'household_member',
        'solicitor' => 'solicitor',
    ];

    /**
     * @param  list<string>  $givingRoles  The contact roles that give a soft credit, in lower case.
     */
    public function __construct(
        private Amounts $amounts,
        private array $givingRoles,
    ) {}

    /**
     * The soft credit that comes with a donation, if there is one, and what
     * was left out.
     *
     * @param  string  $primary  The primary contact of an organization's donation. Blank on a person's, whose primary contact is the donor.
     * @param  int  $donationCents  What the donation comes to.
     * @param  list<Record>  $roles
     * @param  list<Record>  $partial
     * @param  list<Record>  $accounts
     * @return array{SoftCredit|null, array<string, int>}
     */
    public function choose(string $donor, string $primary, int $donationCents, array $roles, array $partial, array $accounts): array
    {
        $leftOut = array_fill_keys([self::OWN, self::TOO_LARGE, self::INCOMPLETE, self::TO_HOUSEHOLDS, self::OTHER_ROLES], 0);
        $found = $this->partialCredits($partial, $leftOut);

        if ($primary !== '') {
            $found = [$primary => $found[$primary] ?? new SoftCredit($primary), ...$found];
        }

        foreach ($roles as $role) {
            $contact = $role->id('ContactId');

            if ($contact === '' || isset($found[$contact])) {
                continue;
            }

            $name = mb_strtolower($role->text('Role'));

            if (in_array($name, $this->givingRoles, true)) {
                $found[$contact] = new SoftCredit($contact, self::TYPES[$name] ?? '');
            } elseif ($contact !== $donor && $role->flag('IsPrimary') !== true) {
                $leftOut[self::OTHER_ROLES]++;
            }
        }

        foreach ($this->accountCredits($accounts, $leftOut) as $account => $credit) {
            $found[$account] = $credit;
        }

        $kept = [];

        foreach ($found as $credit) {
            if ($credit->constituent === $donor) {
                $leftOut[self::OWN]++;
            } elseif ($credit->cents !== null && $credit->cents > $donationCents) {
                $leftOut[self::TOO_LARGE]++;
            } else {
                $kept[] = $credit;
            }
        }

        return [$kept[0] ?? null, array_filter([...$leftOut, self::FURTHER => max(0, count($kept) - 1)])];
    }

    /**
     * The partial soft credits, one for each contact, by the contact's ID.
     *
     * @param  list<Record>  $partial
     * @param  array<string, int>  $leftOut
     * @return array<string, SoftCredit>
     */
    private function partialCredits(array $partial, array &$leftOut): array
    {
        $credits = [];

        foreach ($partial as $record) {
            $contact = $record->id('npsp__Contact__c');
            $cents = $this->amounts->cents($record->text('npsp__Amount__c')) ?? 0;

            if ($contact === '' || $cents <= 0) {
                $leftOut[self::INCOMPLETE]++;

                continue;
            }

            $earlier = $credits[$contact] ?? null;
            $credits[$contact] = new SoftCredit(
                $contact,
                $earlier === null ? (self::TYPES[mb_strtolower($record->text('npsp__Role_Name__c'))] ?? '') : $earlier->type,
                $cents + ($earlier->cents ?? 0),
            );
        }

        return $credits;
    }

    /**
     * The account soft credits, one for each organization, by its ID. A
     * credit to a household names no person, and DonorOS credits people.
     *
     * @param  list<Record>  $accounts
     * @param  array<string, int>  $leftOut
     * @return array<string, SoftCredit>
     */
    private function accountCredits(array $accounts, array &$leftOut): array
    {
        $credits = [];

        foreach ($accounts as $record) {
            $account = $record->id('npsp__Account__c');
            $cents = $this->amounts->cents($record->text('npsp__Amount__c')) ?? 0;

            if ($account === '' || $cents <= 0) {
                $leftOut[self::INCOMPLETE]++;
            } elseif (Accounts::isOfPeople($record, 'npsp__Account__r.')) {
                $leftOut[self::TO_HOUSEHOLDS]++;
            } else {
                $credits[$account] = new SoftCredit($account, cents: $cents + ($credits[$account]->cents ?? 0));
            }
        }

        return $credits;
    }
}
