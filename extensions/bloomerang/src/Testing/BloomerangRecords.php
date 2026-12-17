<?php

declare(strict_types=1);

namespace DonorOS\Bloomerang\Testing;

/**
 * A small organization's records as Bloomerang's API gives them, made by
 * hand for tests. No one in them is real.
 *
 * - Three funds, one no longer active, in Bloomerang's own order, and two
 *   campaigns, one inactive with a goal of nothing.
 * - The Castellanos, a household of two: Marcus with three email addresses,
 *   one of them bad, and asking not to be called; Elena opted out of email,
 *   with a fax number beside her phone.
 * - Riverbend Community Foundation, Priya Natarajan on her own, and June
 *   Okafor, deceased, whose address is bad and who asks for no mail.
 * - Eight transactions: a gift soft-credited to a spouse; a card gift
 *   split between two funds whose soft credits include one to the donor
 *   and more than one to others; a cash gift with a benefit, refunded in
 *   full; a pledge payment; a gift in kind; a pledge and a recurring
 *   donation schedule; and a recurring payment by PayPal. Three were
 *   created at one moment.
 * - Two notes, one with no text, and three interactions, one a mass email.
 */
final class BloomerangRecords
{
    /**
     * Stand in for Bloomerang holding every record here.
     */
    public static function install(): FakeBloomerang
    {
        $fake = FakeBloomerang::install();

        foreach (self::lists() as $list => $records) {
            $fake->with($list, $records);
        }

        return $fake;
    }

    /**
     * @return array<string, list<array<string, mixed>>>
     */
    public static function lists(): array
    {
        return [
            'funds' => self::funds(),
            'campaigns' => self::campaigns(),
            'constituents' => self::constituents(),
            'emails' => self::emails(),
            'phones' => self::phones(),
            'transactions' => self::transactions(),
            'softcredits' => self::softCredits(),
            'refunds' => self::refunds(),
            'notes' => self::notes(),
            'interactions' => self::interactions(),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function funds(): array
    {
        return [
            ['Id' => 102, 'Name' => 'Food Pantry', 'GeneralLedgerClass' => null, 'SortIndex' => 1, 'IsDefault' => true, 'IsActive' => true],
            ['Id' => 101, 'Name' => 'Building Renovation', 'GeneralLedgerClass' => null, 'SortIndex' => 2, 'IsDefault' => false, 'IsActive' => true],
            ['Id' => 103, 'Name' => 'Holiday Meals 2019', 'GeneralLedgerClass' => null, 'SortIndex' => 3, 'IsDefault' => false, 'IsActive' => false],
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function campaigns(): array
    {
        return [
            ['Id' => 201, 'Name' => 'Spring Appeal 2025', 'StartDate' => '2025-04-01', 'EndDate' => '2025-06-30', 'Goal' => FakeBloomerang::number('50000.00'), 'Raised' => FakeBloomerang::number('1000.00'), 'IsActive' => true],
            ['Id' => 202, 'Name' => 'Year-End 2024', 'StartDate' => '2024-11-01', 'EndDate' => '2024-12-31', 'Goal' => FakeBloomerang::number('0'), 'IsActive' => false],
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function constituents(): array
    {
        $person = fn (array $values): array => [
            'Type' => 'Individual', 'Status' => 'Active', 'Prefix' => null, 'MiddleName' => null, 'Suffix' => null, 'IsInHousehold' => false, 'HouseholdId' => null,
            'CommunicationRestrictions' => [], 'EmailInterestType' => 'All', 'PrimaryEmail' => null, 'PrimaryPhone' => null, 'PrimaryAddress' => null,
            'EmailIds' => [], 'PhoneIds' => [], 'AddressIds' => [],
            ...$values,
        ];

        return [
            $person([
                'Id' => 1001, 'AccountNumber' => 1, 'Prefix' => 'Mr.', 'FirstName' => 'Marcus', 'MiddleName' => 'David', 'LastName' => 'Castellano', 'FullName' => 'Marcus Castellano',
                'IsInHousehold' => true, 'IsHeadOfHousehold' => true, 'HouseholdId' => 5001, 'CommunicationRestrictions' => ['DoNotCall'],
                'PrimaryEmail' => ['Id' => 1, 'AccountId' => 1001, 'Type' => 'Work', 'Value' => 'mcastellano@work.example', 'IsPrimary' => true, 'IsBad' => false],
                'PrimaryPhone' => ['Id' => 11, 'AccountId' => 1001, 'Type' => 'Mobile', 'Number' => '(555) 012-3401', 'IsPrimary' => true],
                'PrimaryAddress' => ['Id' => 21, 'AccountId' => 1001, 'Type' => 'Home', 'Street' => "219 Oak Hill Drive\nUnit 2", 'City' => 'Springfield', 'State' => 'OR', 'PostalCode' => '97478', 'Country' => 'United States', 'IsPrimary' => true, 'IsBad' => false],
                'EmailIds' => [1, 2, 3], 'PhoneIds' => [11], 'AddressIds' => [21],
                'Birthdate' => '1972-03-18', 'Employer' => 'Castellano Builders', 'EngagementScore' => 'High',
            ]),
            $person([
                'Id' => 1002, 'AccountNumber' => 2, 'Prefix' => 'Mrs.', 'FirstName' => 'Elena', 'LastName' => 'Castellano', 'FullName' => 'Elena Castellano',
                'IsInHousehold' => true, 'HouseholdId' => 5001, 'EmailInterestType' => 'OptedOut',
                'PrimaryEmail' => ['Id' => 4, 'AccountId' => 1002, 'Type' => 'Home', 'Value' => 'elena.castellano@example.org', 'IsPrimary' => true, 'IsBad' => false],
                'PrimaryPhone' => ['Id' => 12, 'AccountId' => 1002, 'Type' => 'Home', 'Number' => '(555) 012-3400', 'IsPrimary' => true],
                'PrimaryAddress' => ['Id' => 22, 'AccountId' => 1002, 'Street' => "219 Oak Hill Drive\nUnit 2", 'City' => 'Springfield', 'State' => 'OR', 'PostalCode' => '97478', 'Country' => 'United States', 'IsPrimary' => true, 'IsBad' => false],
                'EmailIds' => [4], 'PhoneIds' => [12, 13], 'AddressIds' => [22],
            ]),
            [
                'Id' => 1003, 'AccountNumber' => 3, 'Type' => 'Organization', 'Status' => 'Active', 'FullName' => 'Riverbend Community Foundation', 'LastName' => 'Riverbend Community Foundation',
                'CommunicationRestrictions' => [], 'EmailInterestType' => 'All', 'PrimaryEmail' => null, 'PrimaryPhone' => null, 'EmailIds' => [], 'PhoneIds' => [],
                'PrimaryAddress' => ['Id' => 23, 'AccountId' => 1003, 'Type' => 'Work', 'Street' => "1 Riverbend Plaza\nSuite 400", 'City' => 'Eugene', 'State' => 'OR', 'PostalCode' => '97401', 'Country' => 'United States', 'IsPrimary' => true, 'IsBad' => false],
            ],
            $person([
                'Id' => 1004, 'AccountNumber' => 4, 'FirstName' => 'June', 'LastName' => 'Okafor', 'FullName' => 'June Okafor', 'Status' => 'Deceased',
                'CommunicationRestrictions' => ['DoNotMail', 'DoNotSolicit'],
                'PrimaryAddress' => ['Id' => 24, 'AccountId' => 1004, 'Street' => '88 Elm Street', 'City' => 'Salem', 'State' => 'OR', 'PostalCode' => '97301', 'Country' => 'United States', 'IsPrimary' => true, 'IsBad' => true],
            ]),
            $person([
                'Id' => 1005, 'AccountNumber' => 5, 'FirstName' => 'Priya', 'LastName' => 'Natarajan', 'FullName' => 'Priya Natarajan',
                'PrimaryEmail' => ['Id' => 5, 'AccountId' => 1005, 'Type' => 'Work', 'Value' => 'priya@riverbend.example', 'IsPrimary' => true, 'IsBad' => false],
                'EmailIds' => [5],
            ]),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function emails(): array
    {
        return [
            ['Id' => 1, 'AccountId' => 1001, 'Type' => 'Work', 'Value' => 'mcastellano@work.example', 'IsPrimary' => true, 'IsBad' => false],
            ['Id' => 2, 'AccountId' => 1001, 'Type' => 'Home', 'Value' => 'marcus.castellano@example.org', 'IsPrimary' => false, 'IsBad' => false],
            ['Id' => 3, 'AccountId' => 1001, 'Type' => 'Home', 'Value' => 'old-address@example.net', 'IsPrimary' => false, 'IsBad' => true],
            ['Id' => 4, 'AccountId' => 1002, 'Type' => 'Home', 'Value' => 'elena.castellano@example.org', 'IsPrimary' => true, 'IsBad' => false],
            ['Id' => 5, 'AccountId' => 1005, 'Type' => 'Work', 'Value' => 'priya@riverbend.example', 'IsPrimary' => true, 'IsBad' => false],
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function phones(): array
    {
        return [
            ['Id' => 11, 'AccountId' => 1001, 'Type' => 'Mobile', 'Number' => '(555) 012-3401', 'IsPrimary' => true],
            ['Id' => 12, 'AccountId' => 1002, 'Type' => 'Home', 'Number' => '(555) 012-3400', 'IsPrimary' => true],
            ['Id' => 13, 'AccountId' => 1002, 'Type' => 'Fax', 'Number' => '(555) 012-3499', 'IsPrimary' => false],
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function transactions(): array
    {
        $designation = fn (array $values): array => [
            'Type' => 'Donation', 'NonDeductibleAmount' => FakeBloomerang::number('0'), 'Note' => null, 'AcknowledgementStatus' => 'No',
            'Campaign' => null, 'Appeal' => null, 'Tribute' => null, 'SoftCreditIds' => [],
            ...$values,
        ];
        $transaction = fn (array $values): array => [
            'NonDeductibleAmount' => FakeBloomerang::number('0'), 'CheckNumber' => null, 'InKindDescription' => null, 'InKindType' => null,
            'IsRefunded' => 'No', 'RefundIds' => [], 'AttachmentIds' => [],
            ...$values,
            'AuditTrail' => ['CreatedDate' => $values['AuditTrail'], 'CreatedName' => 'Development Team'],
        ];

        return [
            $transaction([
                'Id' => 3001, 'TransactionNumber' => 1, 'AccountId' => 1001, 'Date' => '2025-04-12', 'Amount' => FakeBloomerang::number('1000.00'),
                'Method' => 'Check', 'CheckNumber' => '1042', 'AuditTrail' => '2025-04-12T15:00:00Z',
                'Designations' => [$designation([
                    'Id' => 4001, 'Amount' => FakeBloomerang::number('1000.00'), 'Note' => 'Renovation gift', 'AcknowledgementStatus' => 'Yes',
                    'Fund' => ['Id' => 101, 'Name' => 'Building Renovation'], 'Campaign' => ['Id' => 201, 'Name' => 'Spring Appeal 2025'], 'SoftCreditIds' => [7001],
                ])],
            ]),
            $transaction([
                'Id' => 3002, 'TransactionNumber' => 2, 'AccountId' => 1001, 'Date' => '2024-12-30', 'Amount' => FakeBloomerang::number('250.00'),
                'Method' => 'CreditCard', 'AuditTrail' => '2025-04-12T15:00:00Z',
                // What Bloomerang holds of a card or an account, which must never reach DonorOS.
                'CreditCardType' => 'Visa', 'CreditCardLastFourDigits' => '4242', 'CreditCardExpMonth' => 9, 'CreditCardExpYear' => 2031,
                'EftAccountType' => 'Checking', 'EftLastFourDigits' => '6789', 'EftRoutingNumber' => '021000021',
                'Designations' => [
                    $designation(['Id' => 4002, 'Amount' => FakeBloomerang::number('150.10'), 'Fund' => ['Id' => 101, 'Name' => 'Building Renovation'], 'Campaign' => ['Id' => 202, 'Name' => 'Year-End 2024']]),
                    $designation(['Id' => 4003, 'Amount' => FakeBloomerang::number('99.90'), 'Fund' => ['Id' => 102, 'Name' => 'Food Pantry'], 'Campaign' => ['Id' => 202, 'Name' => 'Year-End 2024'], 'SoftCreditIds' => [7002, 7003, 7004]]),
                ],
            ]),
            $transaction([
                'Id' => 3003, 'TransactionNumber' => 3, 'AccountId' => 1002, 'Date' => '2025-01-15', 'Amount' => FakeBloomerang::number('75.5'),
                'Method' => 'Cash', 'AuditTrail' => '2025-04-12T15:00:00Z', 'IsRefunded' => 'Yes', 'RefundIds' => [8001],
                'Designations' => [$designation(['Id' => 4004, 'Amount' => FakeBloomerang::number('75.5'), 'NonDeductibleAmount' => FakeBloomerang::number('25.00'), 'Fund' => ['Id' => 102, 'Name' => 'Food Pantry']])],
            ]),
            $transaction([
                'Id' => 3004, 'TransactionNumber' => 4, 'AccountId' => 1003, 'Date' => '2025-02-01', 'Amount' => FakeBloomerang::number('5000'),
                'Method' => 'Eft', 'AuditTrail' => '2025-04-13T09:30:00.250Z',
                'Designations' => [$designation(['Id' => 4005, 'Type' => 'PledgePayment', 'Amount' => FakeBloomerang::number('5000'), 'Fund' => ['Id' => 102, 'Name' => 'Food Pantry']])],
            ]),
            $transaction([
                'Id' => 3005, 'TransactionNumber' => 5, 'AccountId' => 1003, 'Date' => '2025-03-03', 'Amount' => FakeBloomerang::number('1.25E3'),
                'Method' => 'InKind', 'InKindDescription' => 'Ten cases of canned goods', 'InKindType' => 'Goods', 'InKindMarketValue' => FakeBloomerang::number('1250'),
                'AuditTrail' => '2025-04-13T09:30:00.500Z',
                'Designations' => [$designation(['Id' => 4006, 'Amount' => FakeBloomerang::number('1.25E3'), 'AcknowledgementStatus' => 'DoNotAcknowledge', 'Fund' => ['Id' => 101, 'Name' => 'Building Renovation']])],
            ]),
            $transaction([
                'Id' => 3006, 'TransactionNumber' => 6, 'AccountId' => 1001, 'Date' => '2025-05-01', 'Amount' => FakeBloomerang::number('5000.00'),
                'Method' => 'None', 'AuditTrail' => '2025-05-01T12:00:00Z',
                'Designations' => [$designation(['Id' => 4007, 'Type' => 'Pledge', 'Amount' => FakeBloomerang::number('5000.00'), 'Fund' => ['Id' => 101, 'Name' => 'Building Renovation']])],
            ]),
            $transaction([
                'Id' => 3008, 'TransactionNumber' => 8, 'AccountId' => 1005, 'Date' => '2025-06-01', 'Amount' => FakeBloomerang::number('25.00'),
                'Method' => 'None', 'AuditTrail' => '2025-06-01T12:00:00Z',
                'Designations' => [$designation(['Id' => 4009, 'Type' => 'RecurringDonation', 'Amount' => FakeBloomerang::number('25.00'), 'Fund' => ['Id' => 101, 'Name' => 'Building Renovation']])],
            ]),
            // Created later, though numbered earlier.
            $transaction([
                'Id' => 3007, 'TransactionNumber' => 7, 'AccountId' => 1005, 'Date' => '2025-06-01', 'Amount' => FakeBloomerang::number('25.00'),
                'Method' => 'PayPal', 'AuditTrail' => '2025-06-01T12:00:05Z',
                'Designations' => [$designation(['Id' => 4008, 'Type' => 'RecurringDonationPayment', 'Amount' => FakeBloomerang::number('25.00'), 'Fund' => ['Id' => 101, 'Name' => 'Building Renovation']])],
            ]),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function softCredits(): array
    {
        return [
            ['Id' => 7001, 'DesignationId' => 4001, 'TransactionId' => 3001, 'AccountId' => 1002, 'Amount' => FakeBloomerang::number('1000.00')],
            ['Id' => 7002, 'DesignationId' => 4003, 'TransactionId' => 3002, 'AccountId' => 1001, 'Amount' => FakeBloomerang::number('99.90')],
            ['Id' => 7003, 'DesignationId' => 4003, 'TransactionId' => 3002, 'AccountId' => 1005, 'Amount' => FakeBloomerang::number('50.00')],
            ['Id' => 7004, 'DesignationId' => 4003, 'TransactionId' => 3002, 'AccountId' => 1002, 'Amount' => FakeBloomerang::number('49.90')],
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function refunds(): array
    {
        return [
            ['Id' => 8001, 'TransactionId' => 3003, 'Note' => 'Returned', 'Date' => '2025-01-20', 'Amount' => FakeBloomerang::number('75.50')],
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function notes(): array
    {
        return [
            ['Id' => 9001, 'AccountId' => 1001, 'Date' => '2025-10-05', 'Note' => 'Thanked Marcus for the renovation gift.', 'AuditTrail' => ['CreatedDate' => '2025-10-05T15:12:00Z', 'CreatedName' => 'Development Team']],
            ['Id' => 9002, 'AccountId' => 1003, 'Date' => '2025-10-06', 'Note' => '', 'AuditTrail' => ['CreatedDate' => '2025-10-06T15:12:00Z', 'CreatedName' => 'Ana Ruiz']],
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function interactions(): array
    {
        return [
            [
                'Id' => 9501, 'AccountId' => 1003, 'Date' => '2025-11-02', 'Channel' => 'InPerson', 'Purpose' => 'ImpactCultivation', 'Subject' => 'Pantry tour',
                'Note' => 'Toured the pantry with Priya.', 'IsInbound' => false, 'AuditTrail' => ['CreatedDate' => '2025-11-02T10:20:00Z', 'CreatedName' => 'Ana Ruiz'],
            ],
            [
                'Id' => 9502, 'AccountId' => 1001, 'Date' => '2025-11-15', 'Channel' => 'MassEmail', 'Purpose' => 'Newsletter', 'Subject' => 'November news',
                'Note' => 'A newsletter about the year so far.', 'AuditTrail' => ['CreatedDate' => '2025-11-15T08:00:00Z', 'CreatedName' => 'Development Team'],
            ],
            [
                'Id' => 9503, 'AccountId' => 1002, 'Date' => '2025-11-20', 'Channel' => 'TextMessage', 'Purpose' => 'Other', 'Subject' => '',
                'Note' => 'Confirmed two seats at the gala.', 'IsInbound' => true, 'AuditTrail' => ['CreatedDate' => '2025-11-20T18:45:00Z', 'CreatedName' => 'Ana Ruiz'],
            ],
        ];
    }
}
