<?php

declare(strict_types=1);

namespace DonorOS\NeonCrm\Mapping;

/**
 * A Neon CRM account as a constituent.
 *
 * An individual account is a person, whether or not it is linked to a
 * company, and shares a household with the others of its household in Neon
 * CRM. A company account is an organization. Neon CRM keeps a company's
 * email address, phone number, and postal address with the company's
 * primary contact, and they become the organization's.
 *
 * What a person has asked not to be sent is taken only from what says so
 * of every message of its kind. A choice to leave Neon CRM's email
 * campaigns is not a choice to have no email at all: it is counted, for
 * staff to look at.
 */
final class AccountRows
{
    /**
     * @var list<string>
     */
    public const array FIELDS = [
        'legacy_id', 'type', 'prefix', 'first_name', 'middle_name', 'last_name', 'suffix', 'organization_name', 'household_key',
        'email', 'other_emails', 'phone', 'other_phones', 'address_line1', 'address_line2', 'city', 'region', 'postal_code', 'country',
        'do_not_email', 'do_not_mail', 'do_not_call', 'deceased',
    ];

    public const string BAD_EMAILS = 'email addresses that are not written as one';

    public const string NO_STREET = 'postal addresses with no street';

    public const string UNKNOWN_COUNTRIES = 'postal addresses in a country DonorOS does not recognize';

    public const string CAMPAIGN_OPT_OUTS = 'choices to leave email campaigns, which do not refuse all email';

    public const string NO_SOLICITATION = 'requests not to be solicited';

    /**
     * @param  Record  $account  The individual or the company, from within the account.
     * @param  string  $householdId  The household it belongs to. Blank for none.
     */
    public function map(Record $account, bool $isCompany, string $householdId): Mapped
    {
        $contact = $account->record('primaryContact') ?? new Record([]);
        $addresses = $this->primaryFirst($contact->records('addresses'));

        [$emails, $badEmails] = $this->emails($contact);
        $phones = $this->phones($account, $addresses);
        [$address, $leftOut] = $this->address($addresses[0] ?? null);

        $consent = $account->record('consent') ?? new Record([]);
        $refusesEmail = $consent->text('email') === 'DECLINED'
            || ($account->flag('email1OptOut') === true && $account->flag('sendSystemEmail') === false);

        $name = $isCompany
            ? ['organization_name' => $account->text('name')]
            : [
                'prefix' => $contact->text('prefix'),
                'first_name' => $contact->text('firstName'),
                'middle_name' => $contact->text('middleName'),
                'last_name' => $contact->text('lastName'),
                'suffix' => $contact->text('suffix'),
                'household_key' => $householdId,
                'deceased' => $contact->flag('deceased') === true ? 'yes' : '',
            ];

        return new Mapped([[
            'legacy_id' => $account->id('accountId'),
            'type' => $isCompany ? 'organization' : 'individual',
            ...$name,
            'email' => $emails[0] ?? '',
            'other_emails' => implode('; ', array_slice($emails, 1)),
            'phone' => $phones[0] ?? '',
            'other_phones' => implode('; ', array_slice($phones, 1)),
            ...$address,
            'do_not_email' => $refusesEmail ? 'yes' : '',
            'do_not_mail' => $consent->text('mail') === 'DECLINED' ? 'yes' : '',
            'do_not_call' => $consent->text('phone') === 'DECLINED' ? 'yes' : '',
        ]], [
            ...$leftOut,
            self::BAD_EMAILS => $badEmails,
            self::CAMPAIGN_OPT_OUTS => $account->flag('email1OptOut') === true && ! $refusesEmail ? 1 : 0,
            self::NO_SOLICITATION => $account->flag('noSolicitation') === true ? 1 : 0,
        ]);
    }

    /**
     * The address Neon CRM marks as primary, and then the others.
     *
     * @param  list<Record>  $addresses
     * @return list<Record>
     */
    private function primaryFirst(array $addresses): array
    {
        usort($addresses, fn (Record $a, Record $b): int => ($b->flag('isPrimaryAddress') === true) <=> ($a->flag('isPrimaryAddress') === true));

        return $addresses;
    }

    /**
     * The email addresses in Neon CRM's order, and how many were not one.
     *
     * @return array{0: list<string>, 1: int}
     */
    private function emails(Record $contact): array
    {
        $given = array_filter([$contact->text('email1'), $contact->text('email2'), $contact->text('email3')], fn (string $email): bool => $email !== '');
        $good = array_filter($given, fn (string $email): bool => filter_var($email, FILTER_VALIDATE_EMAIL) !== false);

        return [array_values(array_unique($good)), count($given) - count($good)];
    }

    /**
     * The phone numbers, which Neon CRM keeps with each address, those of
     * the primary address first and the number for text messages last. A
     * fax number is not one.
     *
     * @param  list<Record>  $addresses
     * @return list<string>
     */
    private function phones(Record $account, array $addresses): array
    {
        $phones = [];

        foreach ($addresses as $address) {
            array_push($phones, $address->text('phone1'), $address->text('phone2'), $address->text('phone3'));
        }

        $phones[] = $account->text('smsNumber');
        $kept = [];

        foreach ($phones as $phone) {
            // One number may be kept with several addresses, and written in several ways.
            $kept[(string) preg_replace('/\D+/', '', $phone)] ??= $phone;
        }

        unset($kept['']);

        return array_values($kept);
    }

    /**
     * @return array{0: array<string, string>, 1: array<string, int>}
     */
    private function address(?Record $address): array
    {
        if ($address === null) {
            return [[], []];
        }

        $lines = array_values(array_filter(
            [$address->text('addressLine1'), $address->text('addressLine2'), $address->text('addressLine3'), $address->text('addressLine4')],
            fn (string $line): bool => $line !== '',
        ));
        $state = $address->record('stateProvince');
        $region = $state?->text('code') ?? '';
        $region = $region !== '' ? $region : ($state?->text('name') ?? '');
        $region = $region !== '' ? $region : $address->text('territory');
        $country = $address->nameOf('country');
        $code = $country === '' ? '' : Countries::code($country);
        $zip = $address->text('zipCode');
        $suffix = $address->text('zipCodeSuffix');

        if ($lines === []) {
            // An address may be there only to hold a phone number.
            return [[], [self::NO_STREET => $address->text('city').$zip === '' ? 0 : 1]];
        }

        if ($code === null) {
            return [[], [self::UNKNOWN_COUNTRIES => 1]];
        }

        return [[
            'address_line1' => $lines[0],
            'address_line2' => implode(', ', array_slice($lines, 1)),
            'city' => $address->text('city'),
            'region' => $region,
            'postal_code' => $zip !== '' && $suffix !== '' && ! str_contains($zip, '-') ? "{$zip}-{$suffix}" : $zip,
            'country' => $code,
        ], []];
    }
}
