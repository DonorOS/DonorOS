<?php

declare(strict_types=1);

namespace DonorOS\Bloomerang\Mapping;

/**
 * A Bloomerang constituent as a constituent row.
 *
 * An individual in a Bloomerang household is a person in the same
 * household in DonorOS. An organization is an organization. Each keeps its
 * Bloomerang ID, which Bloomerang's transactions, soft credits, notes, and
 * interactions name it by.
 *
 * An email address, a phone number, or a postal address that Bloomerang
 * marks as bad is left out, as is a fax number.
 */
final class ConstituentRows
{
    /**
     * @var list<string>
     */
    public const array FIELDS = [
        'legacy_id', 'type', 'prefix', 'first_name', 'middle_name', 'last_name', 'suffix', 'organization_name', 'household_key', 'household_role',
        'email', 'other_emails', 'phone', 'other_phones', 'address_line1', 'address_line2', 'city', 'region', 'postal_code', 'country',
        'do_not_email', 'do_not_mail', 'do_not_call', 'deceased',
    ];

    /**
     * @param  list<Record>|null  $emails  Every email address the constituent has, when more than the primary one was read.
     * @param  list<Record>|null  $phones  Every phone number the constituent has, when more than the primary one was read.
     */
    public function map(Record $constituent, ?array $emails = null, ?array $phones = null): Mapped
    {
        $isOrganization = $constituent->text('Type') === 'Organization';
        $restrictions = $constituent->words('CommunicationRestrictions');

        [$email, $otherEmails] = $this->mainAndOthers($emails ?? $this->primary($constituent, 'PrimaryEmail'), 'Value');
        [$phone, $otherPhones] = $this->mainAndOthers(
            array_values(array_filter($phones ?? $this->primary($constituent, 'PrimaryPhone'), fn (Record $number): bool => $number->text('Type') !== 'Fax')),
            'Number',
        );

        $name = $isOrganization
            ? ['organization_name' => $constituent->text('FullName') !== '' ? $constituent->text('FullName') : $constituent->text('LastName')]
            : [
                'prefix' => $constituent->text('Prefix'),
                'first_name' => $constituent->text('FirstName'),
                'middle_name' => $constituent->text('MiddleName'),
                'last_name' => $constituent->text('LastName'),
                'suffix' => $constituent->text('Suffix'),
                'household_key' => $constituent->flag('IsInHousehold') === true ? $constituent->id('HouseholdId') : '',
                // Bloomerang says who heads a household, and nothing of the others in it.
                'household_role' => $constituent->flag('IsInHousehold') === true && $constituent->flag('IsHeadOfHousehold') === true ? 'primary' : '',
            ];

        return new Mapped([[
            'legacy_id' => $constituent->id('Id'),
            'type' => $isOrganization ? 'organization' : 'individual',
            ...$name,
            'email' => $email,
            'other_emails' => $otherEmails,
            'phone' => $phone,
            'other_phones' => $otherPhones,
            ...$this->address($constituent->record('PrimaryAddress')),
            'do_not_email' => $constituent->text('EmailInterestType') === 'OptedOut' ? 'yes' : '',
            'do_not_mail' => in_array('DoNotMail', $restrictions, true) ? 'yes' : '',
            'do_not_call' => in_array('DoNotCall', $restrictions, true) ? 'yes' : '',
            'deceased' => $constituent->text('Status') === 'Deceased' ? 'yes' : '',
        ]]);
    }

    /**
     * Whether the constituent has more email addresses than the primary one
     * it carries, which are read separately.
     */
    public static function hasMoreEmails(Record $constituent): bool
    {
        return self::hasMore($constituent, 'EmailIds', 'PrimaryEmail');
    }

    public static function hasMorePhones(Record $constituent): bool
    {
        return self::hasMore($constituent, 'PhoneIds', 'PrimaryPhone');
    }

    private static function hasMore(Record $constituent, string $ids, string $primary): bool
    {
        $count = count($constituent->ids($ids));

        return $count > 1 || ($count === 1 && $constituent->record($primary) === null);
    }

    /**
     * @return list<Record>
     */
    private function primary(Record $constituent, string $key): array
    {
        $primary = $constituent->record($key);

        return $primary === null ? [] : [$primary];
    }

    /**
     * The primary one that is not bad, or the first, and the others joined.
     *
     * @param  list<Record>  $methods
     * @return array{0: string, 1: string}
     */
    private function mainAndOthers(array $methods, string $valueKey): array
    {
        $good = array_values(array_filter($methods, fn (Record $method): bool => $method->flag('IsBad') !== true && $method->text($valueKey) !== ''));

        usort($good, fn (Record $a, Record $b): int => ($b->flag('IsPrimary') === true) <=> ($a->flag('IsPrimary') === true));

        $values = array_values(array_unique(array_map(fn (Record $method): string => $method->text($valueKey), $good)));

        return [$values[0] ?? '', implode('; ', array_slice($values, 1))];
    }

    /**
     * @return array<string, string>
     */
    private function address(?Record $address): array
    {
        if ($address === null || $address->flag('IsBad') === true) {
            return [];
        }

        // Bloomerang keeps a street's lines in one value.
        $lines = array_values(array_filter(array_map(trim(...), preg_split('/\R/', $address->text('Street')) ?: []), fn (string $line): bool => $line !== ''));

        return [
            'address_line1' => $lines[0] ?? '',
            'address_line2' => implode(', ', array_slice($lines, 1)),
            'city' => $address->text('City'),
            'region' => $address->text('State'),
            'postal_code' => $address->text('PostalCode'),
            'country' => $address->text('Country'),
        ];
    }
}
