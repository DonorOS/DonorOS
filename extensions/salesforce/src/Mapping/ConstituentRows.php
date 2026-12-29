<?php

declare(strict_types=1);

namespace DonorOS\Salesforce\Mapping;

/**
 * A Salesforce contact as a person, and an account that is an organization
 * as an organization.
 *
 * A contact's household is the one NPSP gives it: its household account,
 * or its household record where the organization keeps those. A contact in
 * neither, such as one kept under the organization they work for, has a
 * household of their own.
 *
 * The organization a contact belongs to is their primary affiliation in
 * NPSP, or, failing that, the organization they are kept under.
 *
 * An email address that bounced, an address marked as undeliverable, and a
 * detail that an import would refuse the whole person for are left out,
 * and counted.
 */
final class ConstituentRows
{
    /**
     * @var list<string>
     */
    public const array FIELDS = [
        'legacy_id', 'type', 'prefix', 'first_name', 'middle_name', 'last_name', 'suffix', 'organization_name', 'household_key',
        'email', 'other_emails', 'phone', 'other_phones', 'address_line1', 'address_line2', 'city', 'region', 'postal_code', 'country',
        'do_not_email', 'do_not_call', 'deceased', 'affiliation_legacy_id',
    ];

    /**
     * @var list<string>
     */
    public const array CONTACT_COLUMNS = [
        'Id', 'Salutation', 'FirstName', 'LastName', 'npsp__HHId__c',
        'Email', 'IsEmailBounced', 'npe01__HomeEmail__c', 'npe01__WorkEmail__c', 'npe01__AlternateEmail__c', 'npe01__Preferred_Email__c',
        'Phone', 'HomePhone', 'npe01__WorkPhone__c', 'MobilePhone', 'OtherPhone', 'npe01__PreferredPhone__c',
        'MailingStreet', 'MailingCity', 'MailingState', 'MailingPostalCode', 'MailingCountry', 'npsp__Undeliverable_Address__c',
        'HasOptedOutOfEmail', 'DoNotCall', 'npsp__Do_Not_Contact__c', 'npsp__Deceased__c',
        'npsp__Primary_Affiliation__c', 'AccountId', 'Account.npe01__SYSTEMIsIndividual__c', 'Account.npe01__SYSTEM_AccountType__c',
    ];

    /**
     * Columns that only some organizations have.
     *
     * @var list<string>
     */
    public const array CONTACT_OPTIONAL = ['MiddleName', 'Suffix', 'MailingCountryCode'];

    /**
     * @var list<string>
     */
    public const array ORGANIZATION_COLUMNS = [
        'Id', 'Name', 'Phone', 'BillingStreet', 'BillingCity', 'BillingState', 'BillingPostalCode', 'BillingCountry', 'npsp__Undeliverable_Address__c',
        ...Accounts::COLUMNS,
    ];

    /**
     * @var list<string>
     */
    public const array ORGANIZATION_OPTIONAL = ['BillingCountryCode'];

    public const string BOUNCED = 'email addresses that bounced';

    public const string UNUSABLE = 'email addresses and phone numbers DonorOS cannot keep';

    public const string UNDELIVERABLE = 'addresses marked as undeliverable';

    public const string NO_STREET = 'addresses with no street';

    /**
     * The longest phone number an import keeps.
     */
    private const int LONGEST_PHONE = 32;

    /**
     * The columns that hold a contact's email addresses, by what NPSP calls
     * each when it is the preferred one.
     */
    private const array EMAILS = ['Personal' => 'npe01__HomeEmail__c', 'Work' => 'npe01__WorkEmail__c', 'Alternate' => 'npe01__AlternateEmail__c'];

    private const array PHONES = ['Home' => 'HomePhone', 'Work' => 'npe01__WorkPhone__c', 'Mobile' => 'MobilePhone', 'Other' => 'OtherPhone'];

    public function person(Record $contact): Mapped
    {
        $asksForNothing = $contact->flag('npsp__Do_Not_Contact__c') === true;

        [$email, $otherEmails, $emailsLeftOut] = $this->emails($contact);
        [$phone, $otherPhones, $phonesLeftOut] = $this->phones($this->inOrder($contact, 'Phone', self::PHONES, 'npe01__PreferredPhone__c'));
        [$address, $addressLeftOut] = $this->address($contact, 'Mailing');

        return new Mapped([[
            'legacy_id' => $contact->id('Id'),
            'type' => 'individual',
            'prefix' => $contact->text('Salutation'),
            'first_name' => $contact->text('FirstName'),
            'middle_name' => $contact->text('MiddleName'),
            'last_name' => $contact->text('LastName'),
            'suffix' => $contact->text('Suffix'),
            'household_key' => $contact->id('npsp__HHId__c'),
            'email' => $email,
            'other_emails' => $otherEmails,
            'phone' => $phone,
            'other_phones' => $otherPhones,
            ...$address,
            // NPSP's Do Not Contact asks for no call and no email.
            'do_not_email' => $asksForNothing || $contact->flag('HasOptedOutOfEmail') === true ? 'yes' : '',
            'do_not_call' => $asksForNothing || $contact->flag('DoNotCall') === true ? 'yes' : '',
            'deceased' => $contact->flag('npsp__Deceased__c') === true ? 'yes' : '',
            'affiliation_legacy_id' => $this->affiliation($contact),
        ]], $this->counted([$emailsLeftOut, $phonesLeftOut, $addressLeftOut]));
    }

    public function organization(Record $account): Mapped
    {
        if (Accounts::isOfPeople($account)) {
            return new Mapped([]);
        }

        [$phone, , $phonesLeftOut] = $this->phones([$account->text('Phone')]);
        [$address, $addressLeftOut] = $this->address($account, 'Billing');

        return new Mapped([[
            'legacy_id' => $account->id('Id'),
            'type' => 'organization',
            'organization_name' => $account->text('Name'),
            'phone' => $phone,
            ...$address,
        ]], $this->counted([$phonesLeftOut, $addressLeftOut]));
    }

    private function affiliation(Record $contact): string
    {
        $primary = $contact->id('npsp__Primary_Affiliation__c');

        return $primary !== '' || Accounts::isOfPeople($contact, 'Account.') ? $primary : $contact->id('AccountId');
    }

    /**
     * The main email address, the others, and what was left out.
     *
     * @return array{string, string, array<string, int>}
     */
    private function emails(Record $contact): array
    {
        $given = $this->unique($this->inOrder($contact, 'Email', self::EMAILS, 'npe01__Preferred_Email__c'), mb_strtolower(...));

        // Salesforce marks the address in Email as bounced, which NPSP keeps the same as one of the others.
        $bounced = $contact->flag('IsEmailBounced') === true ? mb_strtolower($contact->text('Email')) : '';
        $standing = array_filter($given, fn (string $email): bool => mb_strtolower($email) !== $bounced);
        $valid = array_values(array_filter($standing, fn (string $email): bool => filter_var($email, FILTER_VALIDATE_EMAIL) !== false));

        return [$valid[0] ?? '', implode('; ', array_slice($valid, 1)), [
            self::BOUNCED => count($given) - count($standing),
            self::UNUSABLE => count($standing) - count($valid),
        ]];
    }

    /**
     * The main phone number, the others, and what was left out.
     *
     * @param  list<string>  $given
     * @return array{string, string, array<string, int>}
     */
    private function phones(array $given): array
    {
        $given = $this->unique($given, fn (string $phone): string => (string) preg_replace('/\D/', '', $phone));
        $kept = array_values(array_filter($given, fn (string $phone): bool => mb_strlen($phone) <= self::LONGEST_PHONE));

        return [$kept[0] ?? '', implode('; ', array_slice($kept, 1)), [self::UNUSABLE => count($given) - count($kept)]];
    }

    /**
     * The values of a contact's own column, of the one NPSP is told to
     * prefer, and of the rest, in that order.
     *
     * @param  array<string, string>  $columns
     * @return list<string>
     */
    private function inOrder(Record $contact, string $own, array $columns, string $preference): array
    {
        $preferred = $columns[$contact->text($preference)] ?? null;

        return array_map($contact->text(...), [$own, ...($preferred === null ? [] : [$preferred]), ...array_values($columns)]);
    }

    /**
     * @param  list<string>  $values
     * @param  callable(string): string  $comparedAs
     * @return list<string>
     */
    private function unique(array $values, callable $comparedAs): array
    {
        $unique = [];

        foreach ($values as $value) {
            if ($value !== '') {
                $unique[$comparedAs($value)] ??= $value;
            }
        }

        return array_values($unique);
    }

    /**
     * @param  'Mailing'|'Billing'  $which
     * @return array{array<string, string>, array<string, int>}
     */
    private function address(Record $record, string $which): array
    {
        // Salesforce keeps a street's lines in one value.
        $lines = array_values(array_filter(array_map(trim(...), preg_split('/\R/', $record->text("{$which}Street")) ?: []), fn (string $line): bool => $line !== ''));
        $rest = [
            'city' => $record->text("{$which}City"),
            'region' => $record->text("{$which}State"),
            'postal_code' => $record->text("{$which}PostalCode"),
        ];

        if ($lines === []) {
            return [[], [self::NO_STREET => array_filter($rest) === [] ? 0 : 1]];
        }

        if ($record->flag('npsp__Undeliverable_Address__c') === true) {
            return [[], [self::UNDELIVERABLE => 1]];
        }

        return [[
            'address_line1' => $lines[0],
            'address_line2' => implode(', ', array_slice($lines, 1)),
            ...$rest,
            // The country's code, where the organization keeps countries as a list, and otherwise what was typed.
            'country' => $record->text("{$which}CountryCode") !== '' ? $record->text("{$which}CountryCode") : $record->text("{$which}Country"),
        ], []];
    }

    /**
     * @param  list<array<string, int>>  $counts
     * @return array<string, int>
     */
    private function counted(array $counts): array
    {
        $total = [];

        foreach ($counts as $each) {
            foreach ($each as $what => $count) {
                $total[$what] = ($total[$what] ?? 0) + $count;
            }
        }

        return array_filter($total);
    }
}
