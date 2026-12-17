<?php

declare(strict_types=1);

namespace DonorOS\Virtuous\Testing;

/**
 * A small organization's records as Virtuous's API gives them, made by hand
 * for tests. No one in them is real.
 *
 * - Three projects, one no longer active, and two campaigns, one archived
 *   with a goal of nothing.
 * - The Castellanos, a household of two, with gifts named to each and one
 *   named to neither, and Elena unsubscribed from all email.
 * - Riverbend Community Foundation, with its program officer listed, and a
 *   gift that names her and one of stock that names no one.
 * - A household merged into the Castellanos, and one with no individual.
 * - June Okafor, deceased, whose contact is archived.
 * - Two reversing transactions, one naming the gift it reverses and one
 *   not, and a gift in euros.
 * - Three notes, one of them private.
 */
final class VirtuousRecords
{
    /**
     * Stand in for Virtuous holding every record here.
     */
    public static function install(): FakeVirtuous
    {
        $fake = FakeVirtuous::install()
            ->with('projects', self::projects())
            ->with('campaigns', self::campaigns())
            ->with('contacts', self::contacts())
            ->with('gifts', self::gifts())
            ->with('notes', self::notes());

        foreach (self::segments() as $segment) {
            $fake->withSegment($segment);
        }

        return $fake;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function projects(): array
    {
        return [
            ['id' => 1503, 'name' => 'Building Renovation', 'projectCode' => 'CAP-RENO', 'externalAccountingCode' => '4400', 'description' => 'The new kitchen and loading dock.', 'parentId' => null, 'isActive' => true, 'currentBalance' => FakeVirtuous::number('125000.00')],
            ['id' => 1504, 'name' => 'Food Pantry', 'projectCode' => 'PANTRY', 'externalAccountingCode' => '4000', 'description' => null, 'parentId' => null, 'isActive' => true],
            ['id' => 1505, 'name' => 'Holiday Meals 2019', 'projectCode' => 'HM19', 'externalAccountingCode' => null, 'description' => null, 'parentId' => 1504, 'isActive' => false],
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function campaigns(): array
    {
        return [
            ['campaignId' => 2010, 'name' => 'Spring Appeal 2025', 'description' => 'Direct mail and email in April.', 'startDateTimeUtc' => '2025-04-01T00:00:00Z', 'endDateTimeUtc' => '2025-06-30T00:00:00Z', 'givingGoal' => FakeVirtuous::number('50000.0'), 'isArchived' => false],
            ['campaignId' => 2011, 'name' => 'Year-End 2024', 'description' => null, 'startDateTimeUtc' => '2024-11-01T00:00:00Z', 'endDateTimeUtc' => '2024-12-31T00:00:00Z', 'givingGoal' => FakeVirtuous::number('0'), 'isArchived' => true],
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function segments(): array
    {
        return [
            ['id' => 5100, 'name' => 'Spring Appeal 2025, Direct Mail', 'code' => 'SP-2025-DM', 'campaignId' => 2010, 'campaignName' => 'Spring Appeal 2025'],
            ['id' => 5101, 'name' => 'Year-End 2024, Email', 'code' => 'YE-2024-EM', 'campaignId' => 2011, 'campaignName' => 'Year-End 2024'],
            ['id' => 5102, 'name' => 'Website', 'code' => 'WEB', 'campaignId' => null, 'campaignName' => null],
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function contacts(): array
    {
        $address = ['id' => 400123, 'label' => 'Home', 'address1' => '219 Oak Hill Drive', 'address2' => null, 'city' => 'Springfield', 'state' => 'OR', 'postal' => '97478', 'country' => 'United States', 'isPrimary' => true];

        return [
            [
                'id' => 100234, 'contactType' => 'Household', 'isPrivate' => false, 'name' => 'Marcus Castellano', 'informalName' => 'Marcus & Elena Castellano',
                'mergedIntoContactId' => null, 'address' => $address, 'lifeToDateGiving' => '42500.00',
                'contactIndividuals' => [
                    [
                        'id' => 200234, 'contactId' => 100234, 'prefix' => 'Mr.', 'firstName' => 'Marcus', 'middleName' => 'David', 'lastName' => 'Castellano', 'suffix' => null,
                        'isPrimary' => true, 'isSecondary' => false, 'birthDate' => '1972-03-18T00:00:00Z', 'isDeceased' => false,
                        'contactMethods' => [
                            ['id' => 300101, 'type' => 'Home Email', 'value' => 'marcus.castellano@example.org', 'isOptedIn' => true, 'isPrimary' => false, 'isArchived' => false],
                            ['id' => 300106, 'type' => 'Work Email', 'value' => 'mcastellano@work.example', 'isOptedIn' => true, 'isPrimary' => true, 'isArchived' => false],
                            ['id' => 300107, 'type' => 'Other Email', 'value' => 'old-address@example.net', 'isOptedIn' => false, 'isPrimary' => false, 'isArchived' => true],
                            ['id' => 300102, 'type' => 'Mobile Phone', 'value' => '(555) 012-3401', 'isOptedIn' => true, 'isPrimary' => true, 'isArchived' => false],
                            ['id' => 300103, 'type' => 'Home Phone', 'value' => '(555) 012-3400', 'isOptedIn' => true, 'isPrimary' => false, 'isArchived' => false],
                        ],
                    ],
                    [
                        'id' => 200235, 'contactId' => 100234, 'prefix' => 'Mrs.', 'firstName' => 'Elena', 'middleName' => 'Maria', 'lastName' => 'Castellano', 'suffix' => null,
                        'isPrimary' => false, 'isSecondary' => true, 'isDeceased' => false, 'isGloballyUnsubscribed' => true,
                        'contactMethods' => [
                            ['id' => 300104, 'type' => 'Home Email', 'value' => 'elena.castellano@example.org', 'isOptedIn' => false, 'isPrimary' => true, 'isArchived' => false],
                        ],
                    ],
                ],
            ],
            [
                'id' => 100300, 'contactType' => 'Foundation', 'isPrivate' => false, 'name' => 'Riverbend Community Foundation', 'mergedIntoContactId' => null,
                'address' => ['id' => 400300, 'address1' => '1 Riverbend Plaza', 'address2' => 'Suite 400', 'city' => 'Eugene', 'state' => 'OR', 'postal' => '97401', 'country' => 'United States', 'isPrimary' => true],
                'contactIndividuals' => [
                    [
                        'id' => 200300, 'contactId' => 100300, 'prefix' => null, 'firstName' => 'Priya', 'middleName' => null, 'lastName' => 'Natarajan', 'suffix' => null,
                        'isPrimary' => true, 'isDeceased' => false,
                        'contactMethods' => [
                            ['id' => 300300, 'type' => 'Work Email', 'value' => 'priya@riverbend.example', 'isOptedIn' => true, 'isPrimary' => true, 'isArchived' => false],
                            ['id' => 300301, 'type' => 'Work Phone', 'value' => '(555) 019-4400', 'isOptedIn' => true, 'isPrimary' => true, 'isArchived' => false],
                        ],
                    ],
                ],
            ],
            [
                'id' => 100400, 'contactType' => 'Household', 'name' => 'M. Castellano', 'mergedIntoContactId' => 100234, 'address' => null,
                'contactIndividuals' => [
                    ['id' => 200400, 'contactId' => 100400, 'firstName' => 'M.', 'lastName' => 'Castellano', 'isPrimary' => true, 'contactMethods' => []],
                ],
            ],
            [
                'id' => 100500, 'contactType' => 'Household', 'name' => 'June Okafor', 'mergedIntoContactId' => null,
                'address' => ['id' => 400500, 'address1' => '88 Elm Street', 'city' => 'Salem', 'state' => 'OR', 'postal' => '97301', 'country' => 'United States'],
                'contactIndividuals' => [
                    ['id' => 200500, 'contactId' => 100500, 'firstName' => 'June', 'lastName' => 'Okafor', 'isPrimary' => true, 'isDeceased' => true, 'contactMethods' => []],
                ],
            ],
            ['id' => 100600, 'contactType' => 'Household', 'name' => 'Unknown Household', 'mergedIntoContactId' => null, 'address' => null, 'contactIndividuals' => []],
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function gifts(): array
    {
        $gift = fn (array $values): array => [
            'transactionSource' => null, 'transactionId' => null, 'currencyCode' => 'USD', 'exchangeRate' => 1, 'baseCurrencyCode' => 'USD',
            'segmentId' => null, 'notes' => null, 'receiptDate' => null, 'contactPassthroughId' => null, 'contactIndividualId' => null,
            'giftDesignations' => [], 'pledgePayments' => [], 'recurringGiftPayments' => [], 'isPrivate' => false, 'isTaxDeductible' => true,
            ...$values,
        ];

        return [
            $gift([
                'id' => 500142, 'contactId' => 100234, 'contactIndividualId' => 200234, 'giftType' => 'Check', 'giftDate' => '2025-04-12T00:00:00Z',
                'amount' => FakeVirtuous::number('1000.0'), 'segmentId' => 5100, 'notes' => 'Renovation pledge payment', 'receiptDate' => '2025-04-13T08:00:00Z',
                'giftDesignations' => [['id' => 600210, 'projectId' => 1503, 'project' => 'Building Renovation', 'amountDesignated' => FakeVirtuous::number('1000.0')]],
            ]),
            $gift([
                'id' => 500143, 'contactId' => 100234, 'giftType' => 'Credit', 'giftDate' => '2024-12-30T00:00:00Z', 'amount' => FakeVirtuous::number('250.00'), 'segmentId' => 5101,
                'giftDesignations' => [
                    ['id' => 600211, 'projectId' => 1503, 'amountDesignated' => FakeVirtuous::number('150.10')],
                    ['id' => 600212, 'projectId' => 1504, 'amountDesignated' => FakeVirtuous::number('99.90')],
                ],
            ]),
            $gift([
                'id' => 500144, 'contactId' => 100234, 'contactIndividualId' => 200235, 'giftType' => 'Cash', 'giftDate' => '2025-01-15T00:00:00Z',
                'amount' => FakeVirtuous::number('75.5'), 'isTaxDeductible' => false, 'segmentId' => 5102,
                'giftDesignations' => [['id' => 600213, 'projectId' => 1504, 'amountDesignated' => FakeVirtuous::number('75.5')]],
            ]),
            $gift([
                'id' => 500150, 'contactId' => 100300, 'contactIndividualId' => 200300, 'giftType' => 'EFT', 'giftDate' => '2025-02-01T00:00:00Z',
                'amount' => FakeVirtuous::number('5000'), 'contactPassthroughId' => 100999,
                'giftDesignations' => [['id' => 600220, 'projectId' => 1504, 'amountDesignated' => FakeVirtuous::number('5000')]],
                // Not a field Virtuous gives: it stands for any detail of a payment that must never reach DonorOS.
                'cardNumber' => '4111111111111111', 'bankAccountNumber' => '000123456789',
            ]),
            $gift([
                'id' => 500151, 'contactId' => 100300, 'giftType' => 'Stock', 'giftDate' => '2025-03-03T00:00:00Z', 'amount' => FakeVirtuous::number('1.25E3'),
                'notes' => '10 shares of an index fund',
                'giftDesignations' => [['id' => 600221, 'projectId' => 1503, 'amountDesignated' => FakeVirtuous::number('1250')]],
            ]),
            $gift([
                'id' => 500160, 'contactId' => 100234, 'contactIndividualId' => 200235, 'giftType' => 'Reversing Transaction', 'giftDate' => '2025-01-20T00:00:00Z',
                'amount' => FakeVirtuous::number('-75.5'), 'notes' => 'Returned', 'reversedGiftId' => 500144,
                'giftDesignations' => [['id' => 600230, 'projectId' => 1504, 'amountDesignated' => FakeVirtuous::number('-75.5')]],
            ]),
            $gift([
                'id' => 500161, 'contactId' => 100234, 'contactIndividualId' => 200234, 'giftType' => 'Reversing Transaction', 'giftDate' => '2025-05-01T00:00:00Z',
                'amount' => FakeVirtuous::number('-50.00'), 'notes' => 'Reverses gift 500142 in part',
            ]),
            $gift([
                'id' => 500170, 'contactId' => 100500, 'contactIndividualId' => 200500, 'giftType' => 'Cash', 'giftDate' => '2024-06-01T00:00:00Z',
                'amount' => FakeVirtuous::number('20.00'), 'currencyCode' => 'EUR',
                'giftDesignations' => [['id' => 600240, 'projectId' => 1504, 'amountDesignated' => FakeVirtuous::number('20.00')]],
            ]),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function notes(): array
    {
        return [
            ['id' => 850021, 'contactId' => 100234, 'createDateTimeUtc' => '2025-10-05T15:12:00Z', 'createdByUser' => 'Development Team', 'createdByUserEmail' => 'development@example.org', 'noteDate' => '2025-10-05', 'type' => 'Call', 'note' => 'Thanked Marcus for the renovation gift.', 'important' => true, 'isPrivate' => false],
            ['id' => 850033, 'contactId' => 100300, 'createDateTimeUtc' => '2025-11-02T10:20:00Z', 'createdByUser' => 'Ana Ruiz', 'noteDate' => '2025-11-02', 'type' => 'Site Visit', 'note' => 'Toured the pantry with Priya.', 'important' => false, 'isPrivate' => false],
            ['id' => 850040, 'contactId' => 100234, 'createDateTimeUtc' => '2025-11-03T10:20:00Z', 'createdByUser' => 'Ana Ruiz', 'noteDate' => '2025-11-03', 'type' => 'Note', 'note' => 'A private matter.', 'important' => false, 'isPrivate' => true],
        ];
    }
}
