<?php

declare(strict_types=1);

namespace DonorOS\NeonCrm\Testing;

/**
 * A small made-up nonprofit in Neon CRM, as its API gives the records.
 *
 * The Vales are two people in one household, and Marcus Vale is also linked
 * to a company, which is an account of its own. Among the gifts are one paid
 * in two payments, one refunded in full, one refunded in part, one in kind,
 * and a pledge with a payment received and one to come.
 */
final class NeonCrmRecords
{
    /**
     * Neon CRM, connected and holding every record below.
     */
    public static function install(): FakeNeonCrm
    {
        return FakeNeonCrm::install()
            ->with('funds', self::funds())
            ->with('campaigns', self::campaigns())
            ->with('individuals', self::individuals())
            ->with('companies', self::companies())
            ->with('households', self::households())
            ->with('tenders', self::tenders())
            ->with('recurring', [['id' => 81, 'accountId' => '1002', 'amount' => FakeNeonCrm::number('25.0')], ['id' => 82, 'accountId' => '1005', 'amount' => FakeNeonCrm::number('10.0')]])
            ->with('softCredits', self::softCredits())
            ->with('pledges', self::pledges())
            ->with('pledgePayments', self::pledgePayments())
            ->with('donations', self::donations())
            ->with('activities', self::activities());
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function funds(): array
    {
        return [
            ['id' => '11', 'code' => 'PANTRY', 'name' => 'Food Pantry', 'status' => 'ACTIVE', 'isDefault' => true],
            ['id' => '12', 'code' => 'BLDG', 'name' => 'Building Renovation', 'status' => 'ACTIVE', 'isDefault' => false],
            ['id' => '13', 'code' => null, 'name' => 'Holiday Meals 2019', 'status' => 'INACTIVE', 'isDefault' => false],
        ];
    }

    /**
     * The first is part of the second, which Neon CRM lists after it.
     *
     * @return list<array<string, mixed>>
     */
    public static function campaigns(): array
    {
        return [
            [
                'id' => '21', 'name' => 'Spring Appeal 2025', 'code' => 'SPR25', 'startDate' => '2025-04-01T00:00:00Z', 'endDate' => '2025-06-30T00:00:00Z',
                'parentCampaign' => ['id' => '22', 'name' => 'Annual Giving'], 'status' => 'ACTIVE', 'goal' => FakeNeonCrm::number('5.0E4'),
            ],
            ['id' => '22', 'name' => 'Annual Giving', 'code' => 'ANNUAL', 'startDate' => null, 'endDate' => null, 'parentCampaign' => null, 'status' => 'ACTIVE', 'goal' => FakeNeonCrm::number('0.0')],
            ['id' => '23', 'name' => 'Year-End 2024', 'code' => '', 'startDate' => '2024-11-01T00:00:00Z', 'endDate' => '2024-12-31T00:00:00Z', 'status' => 'INACTIVE', 'goal' => null],
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function individuals(): array
    {
        return [
            [
                'accountId' => '998',
                'noSolicitation' => true,
                'consent' => ['email' => 'NOT_ASKED', 'phone' => 'NOT_ASKED', 'mail' => 'DECLINED', 'sms' => 'NOT_ASKED', 'dataSharing' => 'NOT_ASKED'],
                'sendSystemEmail' => true,
                'email1OptOut' => false,
                'primaryContact' => ['contactId' => '1', 'firstName' => 'June', 'lastName' => 'Okafor', 'deceased' => true, 'addresses' => []],
            ],
            [
                'accountId' => '1001',
                'noSolicitation' => false,
                'consent' => ['email' => 'GIVEN', 'phone' => 'DECLINED', 'mail' => 'GIVEN'],
                'sendSystemEmail' => true,
                'email1OptOut' => false,
                'smsNumber' => '(555) 555-0142',
                'company' => ['id' => '1003', 'name' => 'Larkspur Community Foundation'],
                'primaryContact' => [
                    'contactId' => '2', 'prefix' => 'Mr.', 'firstName' => 'Marcus', 'middleName' => 'David', 'lastName' => 'Vale', 'suffix' => 'Jr.', 'preferredName' => 'Marc',
                    'email1' => 'marcus.vale@example.org', 'email2' => 'mvale@work.example', 'email3' => 'not an address', 'deceased' => false,
                    'addresses' => [
                        ['addressId' => '1', 'isPrimaryAddress' => false, 'addressLine1' => '4 Harbor Way', 'city' => 'Springfield', 'phone1' => '555-555-0143', 'fax' => '555-555-0199'],
                        [
                            'addressId' => '2', 'isPrimaryAddress' => true, 'validAddress' => true, 'addressLine1' => '219 Oak Hill Drive', 'addressLine2' => 'Unit 2', 'addressLine3' => null, 'addressLine4' => null,
                            'city' => 'Springfield', 'stateProvince' => ['code' => 'OR', 'name' => 'Oregon'], 'country' => ['id' => '1', 'name' => 'United States of America'], 'zipCode' => '97478', 'zipCodeSuffix' => '1204',
                            'phone1' => '(555) 555-0141', 'phone1Type' => 'Home', 'phone2' => '555.555.0142', 'phone2Type' => 'Mobile',
                        ],
                    ],
                ],
            ],
            [
                'accountId' => '1002',
                'noSolicitation' => false,
                'consent' => null,
                'sendSystemEmail' => true,
                'email1OptOut' => true,
                'primaryContact' => [
                    'contactId' => '3', 'prefix' => 'Ms.', 'firstName' => 'Elena', 'lastName' => 'Vale', 'email1' => 'elena.vale@example.org', 'deceased' => false,
                    'addresses' => [['addressId' => '3', 'isPrimaryAddress' => true, 'addressLine1' => '219 Oak Hill Drive', 'addressLine2' => 'Unit 2', 'city' => 'Springfield', 'stateProvince' => ['code' => 'OR'], 'country' => ['id' => '1', 'name' => 'United States of America'], 'zipCode' => '97478']],
                ],
            ],
            [
                'accountId' => '1005',
                'noSolicitation' => false,
                'consent' => ['email' => 'DECLINED'],
                'sendSystemEmail' => true,
                'email1OptOut' => true,
                'primaryContact' => [
                    'contactId' => '5', 'firstName' => 'Priya', 'lastName' => 'Anand', 'email1' => 'priya.anand@example.org', 'deceased' => false,
                    'addresses' => [['addressId' => '5', 'isPrimaryAddress' => true, 'addressLine1' => '77 Rue des Tilleuls', 'city' => 'Bruges', 'stateProvince' => null, 'territory' => 'Flanders', 'country' => ['id' => '21', 'name' => 'Belgium'], 'zipCode' => '8000']],
                ],
            ],
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function companies(): array
    {
        return [
            [
                'accountId' => '1003',
                'name' => 'Larkspur Community Foundation',
                'noSolicitation' => false,
                'primaryContactAccountId' => '1001',
                'primaryContact' => [
                    'contactId' => '4', 'firstName' => 'Marcus', 'lastName' => 'Vale', 'email1' => 'grants@larkspur.example',
                    'addresses' => [['addressId' => '4', 'isPrimaryAddress' => true, 'addressLine1' => '12 Market Street', 'city' => 'Salem', 'stateProvince' => ['code' => 'OR'], 'country' => ['id' => '1', 'name' => 'United States of America'], 'zipCode' => '97301', 'phone1' => '(555) 555-0150']],
                ],
            ],
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function households(): array
    {
        return [[
            'id' => '501', 'name' => 'The Vale Household', 'salutation' => 'Marcus and Elena',
            'contacts' => [
                ['accountId' => '1001', 'relationType' => ['id' => '1', 'name' => 'Spouse'], 'isPrimaryHouseHoldContact' => true],
                ['accountId' => '1002', 'relationType' => ['id' => '1', 'name' => 'Spouse'], 'isPrimaryHouseHoldContact' => false],
            ],
        ]];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function tenders(): array
    {
        return [
            ['id' => 1, 'name' => 'Cash'],
            ['id' => 2, 'name' => 'Credit Card (Offline-No Charge)'],
            ['id' => 3, 'name' => 'Check'],
            ['id' => 4, 'name' => 'Credit Card (Online)'],
            ['id' => 5, 'name' => 'In-Kind'],
            ['id' => 6, 'name' => 'Wire Transfer'],
            ['id' => 7, 'name' => 'PayPal'],
            ['id' => 8, 'name' => 'E-Check/ACH'],
            ['id' => 9, 'name' => 'Other'],
        ];
    }

    /**
     * One on a gift, a further one on the same gift, one to a gift's own
     * donor, and one on a membership.
     *
     * @return list<array<string, mixed>>
     */
    public static function softCredits(): array
    {
        return [
            ['id' => '61', 'recipientAccountId' => '1002', 'amount' => FakeNeonCrm::number('1000.0'), 'donationId' => '3001'],
            ['id' => '62', 'recipientAccountId' => '1005', 'amount' => FakeNeonCrm::number('100.0'), 'donationId' => '3001'],
            ['id' => '63', 'recipientAccountId' => '1001', 'amount' => FakeNeonCrm::number('50.0'), 'donationId' => '3002'],
            ['id' => '64', 'recipientAccountId' => '1002', 'amount' => FakeNeonCrm::number('75.0'), 'membershipId' => '700'],
            ['id' => '65', 'recipientAccountId' => '1001', 'amount' => FakeNeonCrm::number('1000.0'), 'donationId' => '3011'],
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function pledges(): array
    {
        return [[
            'id' => '3010', 'accountId' => '1003', 'date' => '2025-02-01T00:00:00Z', 'amount' => FakeNeonCrm::number('3000.0'), 'pledgeStatus' => 'Open', 'anonymousType' => 'No',
            'fund' => ['id' => '12', 'name' => 'Building Renovation'], 'campaign' => ['id' => '21', 'name' => 'Spring Appeal 2025'],
        ]];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function pledgePayments(): array
    {
        return [
            [
                'id' => '3011', 'pledgeId' => '3010', 'date' => '2025-03-01T00:00:00Z', 'installmentId' => '1',
                'payment' => ['id' => '9011', 'amount' => FakeNeonCrm::number('1000.0'), 'paymentStatus' => 'Succeeded', 'tenderType' => 8, 'receivedDate' => '2025-03-03T00:00:00Z', 'ach' => ['routingNumber' => '000000000', 'accountNumber' => '000123456789']],
            ],
            [
                'id' => '3012', 'pledgeId' => '3010', 'date' => '2026-03-01T00:00:00Z', 'installmentId' => '2',
                'payment' => ['id' => '9012', 'amount' => FakeNeonCrm::number('1000.0'), 'paymentStatus' => 'Scheduled', 'tenderType' => 8],
            ],
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function donations(): array
    {
        return [
            self::donation('3001', '1001', '2025-05-02', '1000.0', [
                ['id' => '9001', 'amount' => FakeNeonCrm::number('1000.0'), 'paymentStatus' => 'Succeeded', 'tenderType' => 3, 'receivedDate' => '2025-05-04T00:00:00Z', 'note' => 'Given at the spring breakfast.', 'check' => ['institution' => 'Example Bank', 'routingNumber' => '000000000', 'accountNumber' => '000987654321', 'checkNumber' => '4471']],
            ], ['fund' => ['id' => '12', 'name' => 'Building Renovation'], 'campaign' => ['id' => '21', 'name' => 'Spring Appeal 2025'], 'tribute' => ['name' => 'Rosa Vale', 'type' => 'Memory']]),
            self::donation('3002', '1001', '2024-12-20', '250.1', [
                ['id' => '9002', 'amount' => FakeNeonCrm::number('250.1'), 'paymentStatus' => 'Succeeded', 'tenderType' => 4, 'receivedDate' => '2024-12-20T00:00:00Z', 'creditCardOnline' => ['cardNumberLastFour' => '4242']],
            ], [
                'fund' => ['id' => '11', 'name' => 'Food Pantry'], 'campaign' => ['id' => '23', 'name' => 'Year-End 2024'], 'anonymousType' => 'DonorNameAnonymous', 'purpose' => ['id' => '31', 'name' => 'Holiday meals'],
                'taxDeductibleInfo' => ['nonDeductibleAmount' => FakeNeonCrm::number('40.0'), 'taxDeducibleAmount' => FakeNeonCrm::number('210.1')],
            ]),
            self::donation('3003', '1002', '2025-01-15', '75.5', [
                ['id' => '9003', 'amount' => FakeNeonCrm::number('75.5'), 'paymentStatus' => 'Refunded', 'tenderType' => 4],
            ], ['status' => 'Refunded']),
            self::donation('3004', '1002', '2025-06-10', '100.0', [
                ['id' => '9005', 'amount' => FakeNeonCrm::number('40.0'), 'paymentStatus' => 'Succeeded', 'tenderType' => 1, 'receivedDate' => '2025-07-10T00:00:00Z'],
                ['id' => '9004', 'amount' => FakeNeonCrm::number('60.0'), 'paymentStatus' => 'Succeeded', 'tenderType' => 1, 'receivedDate' => '2025-06-10T00:00:00Z'],
            ]),
            self::donation('3005', '1003', '2025-04-18', '0.0', [
                ['id' => '9006', 'amount' => FakeNeonCrm::number('0.0'), 'paymentStatus' => 'Succeeded', 'tenderType' => 5, 'inKind' => ['fairMarketValue' => FakeNeonCrm::number('1.25E3'), 'nccDescription' => 'Ten cases of canned goods']],
            ]),
            self::donation('3006', '998', '2023-09-30', '5000.0', [
                ['id' => '9007', 'amount' => FakeNeonCrm::number('5000.0'), 'paymentStatus' => 'Succeeded', 'tenderType' => 6],
            ]),
            self::donation('3007', '1005', '2025-08-01', '80.0', [
                ['id' => '9008', 'amount' => FakeNeonCrm::number('80.0'), 'paymentStatus' => 'Partially_Refunded', 'tenderType' => 4],
            ]),
            self::donation('3008', '1005', '2025-08-09', '20.0', [
                ['id' => '9009', 'amount' => FakeNeonCrm::number('20.0'), 'paymentStatus' => 'Failed', 'tenderType' => 4],
            ], ['status' => 'Failed']),
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $payments
     * @param  array<string, mixed>  $more
     * @return array<string, mixed>
     */
    public static function donation(string $id, string $accountId, string $date, string $amount, array $payments, array $more = []): array
    {
        return [
            'id' => $id, 'accountId' => $accountId, 'date' => "{$date}T00:00:00Z", 'amount' => FakeNeonCrm::number($amount), 'status' => 'Succeeded', 'anonymousType' => 'No',
            'fund' => ['id' => '11', 'name' => 'Food Pantry'], 'campaign' => null, 'purpose' => null, 'payments' => $payments, ...$more,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function activities(): array
    {
        return [
            self::activity('999', '1001', '2025-05-12', 'Completed', 'Thanked for the renovation gift', 'He asked for a tour of the new kitchen.', ['activityType' => ['id' => '1', 'name' => 'Phone Call']]),
            self::activity('7002', '1001', '2025-05-20', 'Not Started', 'Send the tour dates', ''),
            // Neon CRM may write several accounts in one value.
            self::activity('7003', '1002,1003', '2025-06-03', 'Completed', 'Kitchen tour', 'Both were there.', ['activityType' => ['id' => '2', 'name' => 'Site Visit'], 'timestamps' => ['createdBy' => '88', 'createdDateTime' => '2025-06-04T00:00:00Z']]),
            self::activity('7004', '1005', '2025-06-05', 'Completed', '', ''),
        ];
    }

    /**
     * @param  array<string, mixed>  $more
     * @return array<string, mixed>
     */
    public static function activity(string $id, string $accountId, string $date, string $status, string $subject, string $note, array $more = []): array
    {
        return [
            'id' => $id, 'subject' => $subject, 'note' => $note, 'activityDates' => ['startDate' => "{$date}T00:00:00Z", 'endDate' => null], 'clientAccount' => [['accountId' => $accountId]],
            'status' => ['id' => '1', 'name' => $status], 'priority' => 'Normal', 'timestamps' => ['createdBy' => 'Dana Whitfield', 'createdDateTime' => "{$date}T09:00:00Z"], ...$more,
        ];
    }
}
