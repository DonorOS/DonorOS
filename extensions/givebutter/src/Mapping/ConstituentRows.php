<?php

declare(strict_types=1);

namespace DonorOS\Givebutter\Mapping;

/**
 * A Givebutter contact as a constituent row.
 *
 * An individual is a person, in the household Givebutter's households hold
 * them in. A company is an organization. Each keeps its Givebutter ID,
 * which Givebutter's transactions and activities name it by.
 *
 * What DonorOS could not keep would hold back the whole contact, so it is
 * left off and counted instead: an email address that is not one, a phone
 * number that is far too long, and an address with no street.
 */
final class ConstituentRows
{
    /**
     * @var list<string>
     */
    public const array FIELDS = [
        'legacy_id', 'type', 'prefix', 'first_name', 'middle_name', 'last_name', 'suffix', 'organization_name', 'household_key',
        'email', 'other_emails', 'phone', 'other_phones', 'address_line1', 'address_line2', 'city', 'region', 'postal_code', 'country',
        'do_not_mail',
    ];

    public const string WITHOUT_NAME = 'contacts with no name';

    public const string UNUSABLE = 'email addresses and phone numbers that are not valid';

    public const string WITHOUT_STREET = 'addresses with no street';

    /**
     * The longest phone number DonorOS keeps.
     */
    private const int LONGEST_PHONE = 32;

    /**
     * @param  string  $householdId  The household the contact is in. Blank when it is in none.
     */
    public function map(Record $contact, string $householdId = ''): Mapped
    {
        $isOrganization = mb_strtolower($contact->text('type')) === 'company';

        $name = $isOrganization
            ? ['organization_name' => $this->first($contact, ['company_name', 'company'])]
            : [
                'first_name' => $this->first($contact, ['first_name', 'preferred_name']),
                'last_name' => $contact->text('last_name'),
            ];

        // Someone who gave an email address and no name cannot be kept as a person. A gift from them is set aside for want of its donor.
        if (implode('', $name) === '') {
            return Mapped::leftOut(self::WITHOUT_NAME);
        }

        $leftOut = [];

        $email = $this->mainAndOthers($contact, 'primary_email', 'emails', fn (string $value): bool => filter_var($value, FILTER_VALIDATE_EMAIL) !== false, $leftOut);
        $phone = $this->mainAndOthers($contact, 'primary_phone', 'phones', fn (string $value): bool => mb_strlen($value) <= self::LONGEST_PHONE, $leftOut);

        return new Mapped([[
            'legacy_id' => $contact->id('id'),
            'type' => $isOrganization ? 'organization' : 'individual',
            ...$name,
            ...($isOrganization ? [] : [
                'prefix' => $contact->text('prefix'),
                'middle_name' => $contact->text('middle_name'),
                'suffix' => $contact->text('suffix'),
                'household_key' => $householdId,
            ]),
            'email' => $email[0] ?? '',
            'other_emails' => implode('; ', array_slice($email, 1)),
            'phone' => $phone[0] ?? '',
            'other_phones' => implode('; ', array_slice($phone, 1)),
            ...$this->address($contact, $leftOut),
            // Only an opt-out that was made on some day. An address may simply never have been subscribed.
            'do_not_mail' => $contact->text('address_unsubscribed_at') !== '' ? 'yes' : '',
        ]], $leftOut);
    }

    /**
     * The primary value and then the others, each once.
     *
     * @param  callable(string): bool  $isUsable
     * @param  array<string, int>  $leftOut
     * @return list<string>
     */
    private function mainAndOthers(Record $contact, string $primary, string $list, callable $isUsable, array &$leftOut): array
    {
        $values = [];

        foreach ([$contact->text($primary), ...array_map(fn (Record $one): string => $one->text('value'), $contact->records($list))] as $value) {
            if ($value !== '') {
                $values[mb_strtolower($value)] ??= $value;
            }
        }

        $usable = array_values(array_filter($values, $isUsable));

        if (count($usable) < count($values)) {
            $leftOut[self::UNUSABLE] = ($leftOut[self::UNUSABLE] ?? 0) + count($values) - count($usable);
        }

        return $usable;
    }

    /**
     * The primary address, or the first that has a street when it has none.
     *
     * @param  array<string, int>  $leftOut
     * @return array<string, string>
     */
    private function address(Record $contact, array &$leftOut): array
    {
        $primary = $contact->record('primary_address');
        $addresses = [...($primary === null ? [] : [$primary]), ...$contact->records('addresses')];
        $address = array_find($addresses, fn (Record $address): bool => $address->text('address_1') !== '');

        if ($address === null) {
            // A donation form may ask for a postal code alone.
            if (array_any($addresses, fn (Record $address): bool => $this->first($address, ['address_2', 'city', 'state', 'zipcode']) !== '')) {
                $leftOut[self::WITHOUT_STREET] = 1;
            }

            return [];
        }

        return [
            'address_line1' => $address->text('address_1'),
            'address_line2' => $address->text('address_2'),
            'city' => $address->text('city'),
            'region' => $address->text('state'),
            'postal_code' => $address->text('zipcode'),
            'country' => $address->text('country'),
        ];
    }

    /**
     * The first of these values that is not blank.
     *
     * @param  list<string>  $keys
     */
    private function first(Record $record, array $keys): string
    {
        foreach ($keys as $key) {
            if ($record->text($key) !== '') {
                return $record->text($key);
            }
        }

        return '';
    }
}
