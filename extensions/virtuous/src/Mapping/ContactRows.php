<?php

declare(strict_types=1);

namespace DonorOS\Virtuous\Mapping;

/**
 * A Virtuous contact as constituent rows.
 *
 * A household contact is a household in DonorOS, and each individual in it
 * a person, with the contact's address. Any other contact, such as an
 * organization or a foundation, is an organization, and each individual
 * listed in it a person of their own who belongs to it, so that their email
 * addresses and phone numbers come along. A contact merged into another is left out: the
 * one it was merged into is read in its place.
 *
 * Their legacy IDs keep the two kinds apart, as Virtuous numbers contacts
 * and individuals separately: `C-` and the contact's ID for an
 * organization, `I-` and the individual's ID for a person.
 */
final class ContactRows
{
    /**
     * @var list<string>
     */
    public const array FIELDS = [
        'legacy_id', 'type', 'prefix', 'first_name', 'middle_name', 'last_name', 'suffix', 'organization_name', 'household_key', 'household_role',
        'email', 'other_emails', 'phone', 'other_phones', 'address_line1', 'address_line2', 'city', 'region', 'postal_code', 'country',
        'do_not_email', 'deceased', 'affiliation_legacy_id',
    ];

    public const string MERGED = 'merged contacts';

    public const string EMPTY_HOUSEHOLD = 'household contacts with no individual';

    /**
     * The rows of one contact, or what it is when it is left out.
     */
    public function map(Record $contact): Mapped
    {
        if ($contact->id('mergedIntoContactId') !== '') {
            return Mapped::leftOut(self::MERGED);
        }

        $individuals = $contact->records('contactIndividuals');

        if (self::isHousehold($contact)) {
            if ($individuals === []) {
                return Mapped::leftOut(self::EMPTY_HOUSEHOLD);
            }

            $address = $this->address($contact);

            return new Mapped(array_map(fn (Record $individual): array => [
                ...$this->person($individual),
                'household_key' => $contact->id('id'),
                'household_role' => $this->householdRole($individual),
                ...$address,
            ], $individuals));
        }

        $legacyId = 'C-'.$contact->id('id');

        return new Mapped([
            [
                'legacy_id' => $legacyId,
                'type' => 'organization',
                'organization_name' => $contact->text('name'),
                ...$this->address($contact),
            ],
            ...array_map(fn (Record $individual): array => [...$this->person($individual), 'affiliation_legacy_id' => $legacyId], $individuals),
        ]);
    }

    /**
     * Whom a contact's gifts and notes go to, unless a gift names one of its
     * individuals: the organization itself, or a household's primary
     * individual, and the first when none is marked primary. Null for a
     * contact that is left out.
     */
    public static function recipient(Record $contact): ?string
    {
        if ($contact->id('mergedIntoContactId') !== '' || $contact->id('id') === '') {
            return null;
        }

        if (! self::isHousehold($contact)) {
            return 'C-'.$contact->id('id');
        }

        $individuals = array_values(array_filter($contact->records('contactIndividuals'), fn (Record $individual): bool => $individual->id('id') !== ''));
        $primary = array_values(array_filter($individuals, fn (Record $individual): bool => $individual->flag('isPrimary') === true))[0] ?? $individuals[0] ?? null;

        return $primary === null ? null : 'I-'.$primary->id('id');
    }

    /**
     * Whether a legacy ID this source gives names an organization.
     */
    public static function isOrganization(string $legacyId): bool
    {
        return str_starts_with($legacyId, 'C-');
    }

    /**
     * Virtuous marks one individual of a household as primary and one as
     * secondary, the two a household is addressed to. It says nothing of
     * the others.
     */
    private function householdRole(Record $individual): string
    {
        return match (true) {
            $individual->flag('isPrimary') === true => 'primary',
            $individual->flag('isSecondary') === true => 'spouse',
            default => '',
        };
    }

    private static function isHousehold(Record $contact): bool
    {
        return mb_strtolower($contact->text('contactType')) === 'household';
    }

    /**
     * @return array<string, string>
     */
    private function person(Record $individual): array
    {
        $methods = array_values(array_filter(
            $individual->records('contactMethods'),
            fn (Record $method): bool => $method->flag('isArchived') !== true && $method->text('value') !== '',
        ));

        [$email, $otherEmails] = $this->mainAndOthers($methods, ['email']);
        [$phone, $otherPhones] = $this->mainAndOthers($methods, ['phone', 'mobile', 'cell']);

        return [
            'legacy_id' => 'I-'.$individual->id('id'),
            'type' => 'individual',
            'prefix' => $individual->text('prefix'),
            'first_name' => $individual->text('firstName'),
            'middle_name' => $individual->text('middleName'),
            'last_name' => $individual->text('lastName'),
            'suffix' => $individual->text('suffix'),
            'email' => $email,
            'other_emails' => $otherEmails,
            'phone' => $phone,
            'other_phones' => $otherPhones,
            // Someone who unsubscribed from all email in Virtuous has asked for none.
            'do_not_email' => $individual->flag('isGloballyUnsubscribed') === true ? 'yes' : '',
            'deceased' => $individual->flag('isDeceased') === true ? 'yes' : '',
        ];
    }

    /**
     * The primary method of a kind, or the first, and the others joined.
     *
     * @param  list<Record>  $methods
     * @param  list<string>  $words  What the kind's name holds, such as "email" in "Home Email".
     * @return array{0: string, 1: string}
     */
    private function mainAndOthers(array $methods, array $words): array
    {
        $ofKind = array_values(array_filter($methods, function (Record $method) use ($words): bool {
            $type = mb_strtolower($method->text('type'));

            return array_any($words, fn (string $word): bool => str_contains($type, $word));
        }));

        usort($ofKind, fn (Record $a, Record $b): int => ($b->flag('isPrimary') === true) <=> ($a->flag('isPrimary') === true));

        $values = array_map(fn (Record $method): string => $method->text('value'), $ofKind);

        return [$values[0] ?? '', implode('; ', array_slice($values, 1))];
    }

    /**
     * @return array<string, string>
     */
    private function address(Record $contact): array
    {
        $address = $contact->record('address');

        if ($address === null) {
            return [];
        }

        return [
            'address_line1' => $address->text('address1'),
            'address_line2' => $address->text('address2'),
            'city' => $address->text('city'),
            'region' => $address->text('state'),
            'postal_code' => $address->text('postal'),
            'country' => $address->text('country'),
        ];
    }
}
