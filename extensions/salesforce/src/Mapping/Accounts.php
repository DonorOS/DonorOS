<?php

declare(strict_types=1);

namespace DonorOS\Salesforce\Mapping;

/**
 * Tells the accounts that stand for people from those of organizations.
 *
 * Salesforce puts every person in an account. NPSP makes one for them: a
 * household account, an account for one person, or one that holds everyone
 * who has no other. It marks each as an individual's. None of these is a
 * constituent of its own: its people are.
 */
final class Accounts
{
    /**
     * The columns of an account that tell.
     *
     * @var list<string>
     */
    public const array COLUMNS = ['npe01__SYSTEMIsIndividual__c', 'npe01__SYSTEM_AccountType__c'];

    /**
     * Whether an account stands for people and not for an organization.
     *
     * @param  string  $through  The path to the account from the record, such as `Account.`, or nothing when the record is the account.
     */
    public static function isOfPeople(Record $record, string $through = ''): bool
    {
        return $record->flag("{$through}npe01__SYSTEMIsIndividual__c") === true
            || $record->text("{$through}npe01__SYSTEM_AccountType__c") === 'Household Account';
    }
}
