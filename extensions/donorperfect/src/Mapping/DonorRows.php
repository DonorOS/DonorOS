<?php

declare(strict_types=1);

namespace DonorOS\DonorPerfect\Mapping;

/**
 * A DonorPerfect donor as constituent rows.
 *
 * DonorPerfect often keeps a couple as one record, with both first names in
 * one field: Marcus and Elena, Vale. DonorOS keeps a person to a record, so
 * they become two people in one household. The first keeps the donor's ID,
 * which gifts name, and the second takes it with -2 after it.
 */
final class DonorRows
{
    /**
     * @var list<string>
     */
    public const array FIELDS = [
        'legacy_id', 'type', 'prefix', 'first_name', 'middle_name', 'last_name', 'suffix', 'organization_name', 'household_key', 'household_role',
        'email', 'other_emails', 'phone', 'other_phones', 'address_line1', 'address_line2', 'city', 'region', 'postal_code', 'country',
        'do_not_email', 'do_not_mail', 'do_not_call', 'deceased',
    ];

    public const string BAD_EMAILS = 'email addresses that are not valid';

    public const string BAD_ADDRESSES = 'postal addresses marked as bad';

    public const string STREETLESS = 'postal addresses with no street';

    public const string DECEASED_COUPLES = 'deceased marks on a record of two people';

    private const string TWO = '/^(.*\S)\s*(?:&|\+|\band\b)\s*(\S.*)$/iu';

    /**
     * Codes DonorPerfect's users give a country that are not the country's own.
     */
    private const array COUNTRIES = ['UK' => 'GB'];

    /**
     * @param  array<string, string>  $noMailReasons  What each NOMAIL_REASON code means, by the code in capitals.
     */
    public function map(Record $donor, array $noMailReasons = []): Mapped
    {
        $leftOut = [];
        $id = $donor->id('donor_id');
        $isOrganization = $donor->isYes('org_rec');
        $people = $isOrganization ? [] : $this->people($donor);
        $isDeceased = $donor->isYes('deceased');

        if ($isDeceased && count($people) > 1) {
            // Which of the two has died is not said, and is not guessed.
            $leftOut[self::DECEASED_COUPLES] = 1;
        }

        [$email, $otherEmails, $badEmails] = $this->emails($donor);

        if ($badEmails > 0) {
            $leftOut[self::BAD_EMAILS] = $badEmails;
        }

        $reason = $donor->text('nomail_reason');
        $meaning = $donor->text('nomail_reason_descr') !== '' ? $donor->text('nomail_reason_descr') : ($noMailReasons[mb_strtoupper($reason)] ?? '');
        [$isBad, $isMissing] = [Codes::saysAddressIsBad($reason, $meaning), Codes::saysAddressIsMissing($reason, $meaning)];

        $address = $this->address($donor);

        if ($address !== [] && ($isBad || $address['address_line1'] === '')) {
            $leftOut[$isBad ? self::BAD_ADDRESSES : self::STREETLESS] = 1;
            $address = [];
        }

        $phones = array_values(array_unique(array_filter(
            [$donor->text('home_phone'), $donor->text('mobile_phone'), $donor->text('business_phone')],
            fn (string $phone): bool => preg_match('/[1-9]/', $phone) === 1,
        )));

        $preferences = [
            'do_not_email' => $donor->isYes('no_email') ? 'yes' : '',
            // No mail because the address is wrong or missing is not a wish.
            'do_not_mail' => $donor->isYes('nomail') && ! $isBad && ! $isMissing ? 'yes' : '',
            'do_not_call' => $donor->isYes('nocall') ? 'yes' : '',
        ];

        $contact = [
            'email' => $email,
            'other_emails' => implode('; ', $otherEmails),
            'phone' => $phones[0] ?? '',
            'other_phones' => implode('; ', array_slice($phones, 1)),
        ];

        if ($isOrganization) {
            return new Mapped([[
                'legacy_id' => $id,
                'type' => 'organization',
                'organization_name' => trim("{$donor->text('first_name')} {$donor->text('last_name')}"),
                ...$contact,
                ...$address,
                ...$preferences,
            ]], $leftOut);
        }

        $rows = [];

        foreach ($people as $index => $person) {
            $rows[] = [
                'legacy_id' => $index === 0 ? $id : "{$id}-2",
                'type' => 'individual',
                ...$person,
                'last_name' => $donor->text('last_name'),
                'suffix' => $index === 0 ? $donor->text('suffix') : '',
                'household_key' => count($people) > 1 ? $id : '',
                // One record that names two people is a couple.
                'household_role' => count($people) > 1 ? ($index === 0 ? 'primary' : 'spouse') : '',
                // One email address and one phone number cannot be said to be the second person's.
                ...($index === 0 ? $contact : []),
                ...$address,
                ...$preferences,
                'deceased' => $isDeceased && count($people) === 1 ? 'yes' : '',
            ];
        }

        return new Mapped($rows, $leftOut);
    }

    /**
     * The one or two people a record names. More than two are left as they
     * are written, for DonorOS to set the row aside.
     *
     * @return list<array{prefix: string, first_name: string, middle_name: string}>
     */
    private function people(Record $donor): array
    {
        [$first, $middle, $title] = [$donor->text('first_name'), $donor->text('middle_name'), $donor->text('title')];

        if (preg_match(self::TWO, $first, $names) !== 1 || preg_match(self::TWO, $names[1]) === 1 || str_contains($first, ',')) {
            return [['prefix' => $title, 'first_name' => $first, 'middle_name' => $middle]];
        }

        // Mr. and Mrs. is a title for each. Any other says nothing of the second person.
        $titles = preg_match(self::TWO, $title, $both) === 1 ? [$both[1], $both[2]] : [$title, ''];

        return [
            ['prefix' => $titles[0], 'first_name' => $names[1], 'middle_name' => $middle],
            ['prefix' => $titles[1], 'first_name' => $names[2], 'middle_name' => ''],
        ];
    }

    /**
     * The first valid email address, the others, and how many are not valid.
     *
     * @return array{0: string, 1: list<string>, 2: int}
     */
    private function emails(Record $donor): array
    {
        $valid = [];
        $bad = 0;

        foreach (array_filter(array_map(trim(...), preg_split('/[;,]+/', $donor->text('email')) ?: []), fn (string $written): bool => $written !== '') as $written) {
            // Two may be written with only a space between them, or one after a name.
            $found = array_filter(preg_split('/\s+/', $written) ?: [], fn (string $email): bool => filter_var($email, FILTER_VALIDATE_EMAIL) !== false);
            $valid = [...$valid, ...$found];
            $bad += $found === [] ? 1 : 0;
        }

        $valid = array_values(array_unique($valid));

        return [$valid[0] ?? '', array_slice($valid, 1), $bad];
    }

    /**
     * @return array<string, string> Empty when the record gives no address at all.
     */
    private function address(Record $donor): array
    {
        $country = $donor->text('country');
        [$first, $second] = [$donor->text('address'), $donor->text('address2')];

        // A street written on the second line alone is still the street.
        $address = [
            'address_line1' => $first !== '' ? $first : $second,
            'address_line2' => $first !== '' ? $second : '',
            'city' => $donor->text('city'),
            'region' => $donor->text('state'),
            'postal_code' => $donor->text('zip'),
        ];

        return implode('', $address) === '' ? [] : [...$address, 'country' => self::COUNTRIES[mb_strtoupper($country)] ?? $country];
    }
}
