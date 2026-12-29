<?php

declare(strict_types=1);

namespace DonorOS\Salesforce\Testing;

/**
 * A small nonprofit's records as Salesforce with NPSP keeps them, for the
 * tests. Every person and organization is made up.
 *
 * The Vale household has two people. June Okafor has died, and part of her
 * last gift was refunded. Priya Anand has an account of her own, as NPSP's
 * older one-to-one model gives. Dana Whitlock is a contact of a foundation.
 */
final class SalesforceRecords
{
    /**
     * Stand in for Salesforce with these records in it.
     */
    public static function install(): FakeSalesforce
    {
        return FakeSalesforce::install()
            ->with('Organization', [['Id' => self::id('00D', 1), 'Name' => 'Riverside Food Bank']])
            ->with('User', [['Id' => self::id('005', 1), 'Name' => 'Avery Lindqvist']])
            ->with('npsp__General_Accounting_Unit__c', self::funds())
            ->with('Campaign', self::campaigns())
            ->with('Account', self::accounts())
            ->with('Contact', self::contacts())
            ->with('Opportunity', self::opportunities())
            ->with('npe01__OppPayment__c', self::payments())
            ->with('npsp__Allocation__c', self::allocations())
            ->with('OpportunityContactRole', self::roles())
            ->with('npsp__Partial_Soft_Credit__c', [
                ['Id' => self::id('a0P', 1), 'npsp__Opportunity__c' => self::id('006', 2), 'npsp__Contact__c' => self::id('003', 5), 'npsp__Amount__c' => FakeSalesforce::number('125.0'), 'npsp__Role_Name__c' => 'Solicitor'],
            ])
            ->with('npsp__Account_Soft_Credit__c', [
                ['Id' => self::id('a0S', 1), 'npsp__Opportunity__c' => self::id('006', 5), 'npsp__Account__c' => self::id('001', 5), 'npsp__Amount__c' => FakeSalesforce::number('100.0')],
            ])
            ->with('Task', self::tasks())
            ->with('Event', self::events());
    }

    /**
     * The ID of a record: the three characters of its object, and its place
     * in the lists below.
     */
    public static function id(string $prefix, int $place): string
    {
        return FakeSalesforce::id($prefix, $place);
    }

    /**
     * A text with each ID in it as its object's three characters and its
     * place, such as 003-1, which is easier to compare.
     */
    public static function short(string $text): string
    {
        return (string) preg_replace_callback('/\b(\w{3})0*([1-9]\d*)[A-Z0-5]{3}\b/', fn (array $id): string => strlen($id[0]) === 18 ? "{$id[1]}-{$id[2]}" : $id[0], $text);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function funds(): array
    {
        return [
            ['Id' => self::id('a0G', 1), 'Name' => 'Food Pantry', 'npsp__Active__c' => true, 'npsp__Description__c' => 'Groceries and hot meals'],
            ['Id' => self::id('a0G', 2), 'Name' => 'Building Renovation', 'npsp__Active__c' => true],
            ['Id' => self::id('a0G', 3), 'Name' => 'Holiday Meals 2019'],
        ];
    }

    /**
     * The mailing is part of a campaign that was made after it.
     *
     * @return list<array<string, mixed>>
     */
    private static function campaigns(): array
    {
        return [
            ['Id' => self::id('701', 1), 'Name' => 'Spring Mailing', 'ParentId' => self::id('701', 3), 'StartDate' => '2025-04-01', 'EndDate' => '2025-06-30', 'IsActive' => true],
            ['Id' => self::id('701', 2), 'Name' => 'Year-End 2024', 'StartDate' => '2024-11-01', 'EndDate' => '2024-12-31'],
            ['Id' => self::id('701', 3), 'Name' => 'Annual Fund 2025', 'StartDate' => '2025-01-01', 'IsActive' => true],
            ['Id' => self::id('701', 4), 'Name' => 'Lapsed Donors', 'ParentId' => self::id('701', 1), 'IsActive' => true],
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function accounts(): array
    {
        return [
            ['Id' => self::id('001', 1), 'Name' => 'Vale Household', 'npe01__SYSTEMIsIndividual__c' => true, 'npe01__SYSTEM_AccountType__c' => 'Household Account', 'npe01__One2OneContact__c' => self::id('003', 1)],
            ['Id' => self::id('001', 2), 'Name' => 'Okafor Household', 'npe01__SYSTEMIsIndividual__c' => true, 'npe01__SYSTEM_AccountType__c' => 'Household Account', 'npe01__One2OneContact__c' => self::id('003', 3)],
            [
                'Id' => self::id('001', 3), 'Name' => 'Larkfield Community Foundation', 'Phone' => '(555) 555-0130',
                'BillingStreet' => "1 Larkfield Plaza\r\nSuite 400", 'BillingCity' => 'Eugene', 'BillingState' => 'OR', 'BillingPostalCode' => '97401', 'BillingCountry' => 'United States',
            ],
            ['Id' => self::id('001', 4), 'Name' => 'Priya Anand', 'npe01__SYSTEMIsIndividual__c' => true, 'npe01__SYSTEM_AccountType__c' => 'One-to-One Individual', 'npe01__One2OneContact__c' => self::id('003', 5)],
            ['Id' => self::id('001', 5), 'Name' => 'Brightwater Hardware'],
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function contacts(): array
    {
        $home = ['MailingStreet' => "14 Alder Lane\r\nApartment 3", 'MailingCity' => 'Springfield', 'MailingState' => 'OR', 'MailingPostalCode' => '97478', 'MailingCountry' => 'United States'];

        return [
            [
                'Id' => self::id('003', 1), 'AccountId' => self::id('001', 1), 'npsp__HHId__c' => self::id('001', 1), 'Salutation' => 'Ms.', 'FirstName' => 'Marian', 'LastName' => 'Vale',
                'Email' => 'marian.vale@example.org', 'npe01__HomeEmail__c' => 'Marian.Vale@example.org', 'npe01__WorkEmail__c' => 'marian@larkfield.example', 'npe01__Preferred_Email__c' => 'Personal',
                'Phone' => '(555) 555-0102', 'HomePhone' => '(555) 555-0101', 'MobilePhone' => '555-555-0102', 'npe01__PreferredPhone__c' => 'Mobile',
                ...$home, 'DoNotCall' => true,
            ],
            [
                'Id' => self::id('003', 2), 'AccountId' => self::id('001', 1), 'npsp__HHId__c' => self::id('001', 1), 'FirstName' => 'Theo', 'LastName' => 'Vale',
                'Email' => 'theo.old@example.org', 'IsEmailBounced' => true, 'npe01__HomeEmail__c' => 'theo.old@example.org', 'npe01__AlternateEmail__c' => 'theo.vale@example.org',
                ...$home, 'HasOptedOutOfEmail' => true, 'npsp__Primary_Affiliation__c' => self::id('001', 5),
            ],
            [
                'Id' => self::id('003', 3), 'AccountId' => self::id('001', 2), 'npsp__HHId__c' => self::id('001', 2), 'FirstName' => 'June', 'LastName' => 'Okafor',
                'MailingStreet' => '8 Mill Road', 'MailingCity' => 'Springfield', 'npsp__Undeliverable_Address__c' => true, 'npsp__Deceased__c' => true,
            ],
            ['Id' => self::id('003', 4), 'AccountId' => self::id('001', 3), 'FirstName' => 'Dana', 'LastName' => 'Whitlock', 'Email' => 'dana@larkfield.example', 'npe01__WorkEmail__c' => 'dana@larkfield.example', 'npe01__WorkPhone__c' => '(555) 555-0131'],
            ['Id' => self::id('003', 5), 'AccountId' => self::id('001', 4), 'FirstName' => 'Priya', 'LastName' => 'Anand', 'Email' => 'priya.anand@example.org', 'npsp__Do_Not_Contact__c' => true],
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function opportunities(): array
    {
        $vales = ['AccountId' => self::id('001', 1)];

        return [
            // One payment of the whole, three quarters of it given to funds by percentage.
            [
                'Id' => self::id('006', 1), ...$vales, 'npsp__Primary_Contact__c' => self::id('003', 1), 'Amount' => FakeSalesforce::number('100.01'), 'CloseDate' => '2025-04-12', 'IsWon' => true,
                'CampaignId' => self::id('701', 1), 'Description' => 'In thanks for the pantry', 'npsp__Acknowledgment_Status__c' => 'Acknowledged', 'npsp__Acknowledgment_Date__c' => '2025-04-15',
            ],
            // A pledge paid in part, which goes to two funds by amount.
            ['Id' => self::id('006', 2), ...$vales, 'npsp__Primary_Contact__c' => self::id('003', 2), 'Amount' => FakeSalesforce::number('1250.0'), 'CloseDate' => '2025-12-31'],
            // A prospect.
            ['Id' => self::id('006', 3), ...$vales, 'npsp__Primary_Contact__c' => self::id('003', 1), 'Amount' => FakeSalesforce::number('2500.0'), 'CloseDate' => '2027-06-30'],
            // Won, and its payment never marked as paid.
            ['Id' => self::id('006', 4), ...$vales, 'npsp__Primary_Contact__c' => self::id('003', 1), 'Amount' => FakeSalesforce::number('40.0'), 'CloseDate' => '2025-05-01', 'IsWon' => true],
            // An organization's gift, made through its contact.
            ['Id' => self::id('006', 5), 'AccountId' => self::id('001', 3), 'npsp__Primary_Contact__c' => self::id('003', 4), 'Amount' => FakeSalesforce::number('5000.0'), 'CloseDate' => '2025-06-02', 'IsWon' => true, 'CampaignId' => self::id('701', 3), 'npsp__Acknowledgment_Status__c' => 'To Be Acknowledged'],
            // A gift that was refunded in part.
            ['Id' => self::id('006', 6), 'AccountId' => self::id('001', 2), 'npsp__Primary_Contact__c' => self::id('003', 3), 'Amount' => FakeSalesforce::number('75.5'), 'CloseDate' => '2024-11-20', 'IsWon' => true, 'CampaignId' => self::id('701', 2)],
            // Goods, with no payment.
            [
                'Id' => self::id('006', 7), 'AccountId' => self::id('001', 5), 'Amount' => FakeSalesforce::number('1.25E3'), 'CloseDate' => '2025-07-08', 'IsWon' => true,
                'npsp__In_Kind_Type__c' => 'Goods', 'npsp__In_Kind_Description__c' => '<p>Ten sets of steel shelves &amp; bolts</p>', 'npsp__Fair_Market_Value__c' => FakeSalesforce::number('1250.0'),
            ],
            // A gift that names no contact, from an account for one person.
            ['Id' => self::id('006', 8), 'AccountId' => self::id('001', 4), 'Amount' => FakeSalesforce::number('25.0'), 'CloseDate' => '2025-08-15', 'IsWon' => true],
            // Attendance recorded with no money.
            ['Id' => self::id('006', 9), 'AccountId' => self::id('001', 4), 'Amount' => FakeSalesforce::number('0.0'), 'CloseDate' => '2025-08-16', 'IsWon' => true],
            // A pledge that was given up.
            ['Id' => self::id('006', 10), 'AccountId' => self::id('001', 2), 'npsp__Primary_Contact__c' => self::id('003', 3), 'Amount' => FakeSalesforce::number('60.0'), 'CloseDate' => '2024-10-01'],
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function payments(): array
    {
        return [
            self::payment(1, 1, '100.01', '2025-04-12', ['npe01__Payment_Method__c' => 'Check', 'npe01__Check_Reference_Number__c' => '1042']),
            self::payment(2, 2, '333.33', '2025-01-15', ['npe01__Payment_Method__c' => 'EFT', 'npsp__Payment_Acknowledgment_Status__c' => 'Acknowledged']),
            self::payment(3, 2, '333.33', '2025-02-15', ['npe01__Payment_Method__c' => 'EFT']),
            self::payment(4, 2, '333.34', '2025-03-15', ['npe01__Payment_Method__c' => 'EFT']),
            self::payment(5, 2, '250.0', null, ['npe01__Paid__c' => false]),
            self::payment(6, 4, '40.0', null, ['npe01__Paid__c' => false]),
            self::payment(7, 5, '5000.0', '2025-06-02', ['npe01__Payment_Method__c' => 'ACH', 'npsp__ACH_Last_4__c' => '6789']),
            self::payment(8, 6, '75.5', '2024-11-20', ['npe01__Payment_Method__c' => 'Cash']),
            self::payment(9, 6, '-25.5', '2024-12-02', ['npsp__OriginalPayment__c' => self::id('a01', 8), 'npsp__DebitType__c' => 'Partial Refund']),
            self::payment(10, 8, '25.0', '2025-08-15', ['npe01__Payment_Method__c' => 'Credit Card', 'npsp__Card_Last_4__c' => '4242', 'npsp__Card_Network__c' => 'Visa']),
            self::payment(11, 10, '60.0', null, ['npe01__Paid__c' => false, 'npe01__Written_Off__c' => true]),
        ];
    }

    /**
     * A paid payment of an opportunity.
     *
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    public static function payment(int $place, int $opportunity, string $amount, ?string $date, array $values = []): array
    {
        return [
            'Id' => self::id('a01', $place), 'npe01__Opportunity__c' => self::id('006', $opportunity), 'npe01__Payment_Amount__c' => FakeSalesforce::number($amount),
            'npe01__Payment_Date__c' => $date, 'npe01__Paid__c' => true, ...$values,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function allocations(): array
    {
        return [
            self::allocation(1, 1, 2, ['npsp__Percent__c' => FakeSalesforce::number('50.0'), 'npsp__Amount__c' => FakeSalesforce::number('50.01')]),
            self::allocation(2, 1, 1, ['npsp__Percent__c' => FakeSalesforce::number('25.0'), 'npsp__Amount__c' => FakeSalesforce::number('25.0')]),
            self::allocation(3, 2, 1, ['npsp__Amount__c' => FakeSalesforce::number('500.0')]),
            self::allocation(4, 2, 2, ['npsp__Amount__c' => FakeSalesforce::number('750.0')]),
            self::allocation(5, 5, 1, ['npsp__Amount__c' => FakeSalesforce::number('5000.0')]),
        ];
    }

    /**
     * An allocation of an opportunity to a fund.
     *
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    public static function allocation(int $place, int $opportunity, int $fund, array $values): array
    {
        return ['Id' => self::id('a0A', $place), 'npsp__Opportunity__c' => self::id('006', $opportunity), 'npsp__General_Accounting_Unit__c' => self::id('a0G', $fund), ...$values];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function roles(): array
    {
        return [
            self::role(1, 1, 1, 'Donor', isPrimary: true),
            self::role(2, 1, 2, 'Soft Credit'),
            self::role(3, 2, 2, 'Donor', isPrimary: true),
            self::role(4, 2, 1, 'Household Member'),
            self::role(5, 5, 4, 'Soft Credit', isPrimary: true),
        ];
    }

    /**
     * A contact's role on an opportunity.
     *
     * @return array<string, mixed>
     */
    public static function role(int $place, int $opportunity, int $contact, string $role, bool $isPrimary = false): array
    {
        return ['Id' => self::id('00K', $place), 'OpportunityId' => self::id('006', $opportunity), 'ContactId' => self::id('003', $contact), 'Role' => $role, 'IsPrimary' => $isPrimary];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function tasks(): array
    {
        $written = ['CreatedById' => self::id('005', 1), 'CreatedDate' => '2025-04-14T17:05:00.000+0000'];

        return [
            ['Id' => self::id('00T', 1), ...$written, 'WhoId' => self::id('003', 1), 'Subject' => 'Thank-you call', 'Description' => 'Marian asked about the spring renovation.', 'IsClosed' => true, 'TaskSubtype' => 'Call', 'ActivityDate' => '2025-04-14'],
            ['Id' => self::id('00T', 2), ...$written, 'WhoId' => self::id('003', 1), 'Subject' => 'Send the annual report', 'TaskSubtype' => 'Task', 'ActivityDate' => '2025-05-01'],
            ['Id' => self::id('00T', 3), ...$written, 'WhoId' => self::id('003', 1), 'Subject' => 'List Email: April newsletter', 'IsClosed' => true, 'TaskSubtype' => 'ListEmail', 'ActivityDate' => '2025-04-02'],
            // Salesforce archived this one.
            ['Id' => self::id('00T', 4), ...$written, 'WhoId' => self::id('003', 2), 'Subject' => 'Email: Pledge', 'Description' => 'Theo will give monthly.', 'IsClosed' => true, 'TaskSubtype' => 'Email', 'CompletedDateTime' => '2023-09-08T09:30:00.000+0000', 'IsArchived' => true],
            // A lead is not a contact.
            ['Id' => self::id('00T', 5), ...$written, 'WhoId' => self::id('00Q', 1), 'Subject' => 'Introduced at the market', 'IsClosed' => true, 'TaskSubtype' => 'Task', 'ActivityDate' => '2025-04-20'],
            ['Id' => self::id('00T', 6), ...$written, 'WhoId' => self::id('003', 3), 'IsClosed' => true, 'TaskSubtype' => 'Task', 'ActivityDate' => '2025-04-20'],
            ['Id' => self::id('00T', 7), ...$written, 'WhoId' => self::id('003', 3), 'Subject' => 'Entered by mistake', 'IsClosed' => true, 'TaskSubtype' => 'Task', 'ActivityDate' => '2025-04-20', 'IsDeleted' => true],
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function events(): array
    {
        $written = ['CreatedById' => self::id('005', 1)];

        return [
            ['Id' => self::id('00U', 1), ...$written, 'WhoId' => self::id('003', 4), 'Subject' => 'Pantry tour', 'Description' => 'Walked Dana through the new cold store.', 'ActivityDate' => '2025-05-20', 'StartDateTime' => '2025-05-20T16:00:00.000+0000'],
            ['Id' => self::id('00U', 2), ...$written, 'WhoId' => self::id('003', 4), 'Subject' => 'Lunch', 'ActivityDate' => '2025-05-21', 'IsPrivate' => true],
            ['Id' => self::id('00U', 3), ...$written, 'WhoId' => self::id('003', 4), 'Subject' => 'Site visit', 'ActivityDate' => '2099-05-21'],
        ];
    }
}
