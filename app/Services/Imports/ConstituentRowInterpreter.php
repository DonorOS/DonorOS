<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Enums\AffiliationRole;
use App\Enums\ConstituentType;
use App\Enums\HouseholdRole;
use App\Services\Constituents\MatchKeyService;
use App\Services\Imports\Data\ParsedRow;
use App\Services\Organization\OrganizationSettingsService;
use Closure;

/**
 * Reads one row of a constituent file: who it is, how to reach them, what
 * they have asked not to be sent, and the organization they belong to.
 *
 * One email address and one phone number are imported: the row's own, or,
 * when that is blank, the first of the others it gives. A row that gives
 * another that is not the same says so, to be counted.
 */
final class ConstituentRowInterpreter
{
    private const array INDIVIDUAL = ['individual', 'person', 'people', 'ind', 'i', ...self::HOUSEHOLD];

    /**
     * The types that say a row is a household. One that also gives a
     * person's name is that person.
     */
    private const array HOUSEHOLD = ['household', 'householdaccount', 'family'];

    private const array ORGANIZATION = [
        'organization', 'organisation', 'org', 'o', 'company', 'business', 'corporation', 'corporate', 'foundation', 'nonprofit',
        'church', 'group', 'government', 'school',
    ];

    /**
     * What a file calls each role at an organization.
     */
    private const array AFFILIATION_ROLES = [
        'employee' => AffiliationRole::Employee, 'staff' => AffiliationRole::Employee, 'staffmember' => AffiliationRole::Employee,
        'employer' => AffiliationRole::Employee, 'employment' => AffiliationRole::Employee, 'worksat' => AffiliationRole::Employee,
        'worksfor' => AffiliationRole::Employee,
        'boardmember' => AffiliationRole::BoardMember, 'board' => AffiliationRole::BoardMember, 'trustee' => AffiliationRole::BoardMember,
        'owner' => AffiliationRole::Owner, 'coowner' => AffiliationRole::Owner, 'founder' => AffiliationRole::Owner,
        'dafadvisor' => AffiliationRole::DafAdvisor, 'donoradvisor' => AffiliationRole::DafAdvisor, 'fundadvisor' => AffiliationRole::DafAdvisor,
        'contact' => AffiliationRole::Contact, 'contactperson' => AffiliationRole::Contact, 'maincontact' => AffiliationRole::Contact,
        'primarycontact' => AffiliationRole::Contact,
        'other' => AffiliationRole::Other,
    ];

    /**
     * What a file calls each role in a household.
     */
    private const array HOUSEHOLD_ROLES = [
        'primary' => HouseholdRole::Primary, 'primarymember' => HouseholdRole::Primary, 'primarycontact' => HouseholdRole::Primary,
        'head' => HouseholdRole::Primary, 'headofhousehold' => HouseholdRole::Primary, 'householdhead' => HouseholdRole::Primary,
        'hoh' => HouseholdRole::Primary, 'self' => HouseholdRole::Primary,
        'spouse' => HouseholdRole::Spouse, 'partner' => HouseholdRole::Spouse, 'spousepartner' => HouseholdRole::Spouse,
        'spouseorpartner' => HouseholdRole::Spouse, 'domesticpartner' => HouseholdRole::Spouse, 'lifepartner' => HouseholdRole::Spouse,
        'husband' => HouseholdRole::Spouse, 'wife' => HouseholdRole::Spouse, 'secondary' => HouseholdRole::Spouse,
        'secondarymember' => HouseholdRole::Spouse, 'secondarycontact' => HouseholdRole::Spouse,
        'child' => HouseholdRole::Child, 'son' => HouseholdRole::Child, 'daughter' => HouseholdRole::Child,
        'stepchild' => HouseholdRole::Child, 'stepson' => HouseholdRole::Child, 'stepdaughter' => HouseholdRole::Child,
        'dependent' => HouseholdRole::Child, 'dependant' => HouseholdRole::Child,
        'other' => HouseholdRole::Other, 'member' => HouseholdRole::Other, 'householdmember' => HouseholdRole::Other,
        'parent' => HouseholdRole::Other, 'mother' => HouseholdRole::Other, 'father' => HouseholdRole::Other,
        'sibling' => HouseholdRole::Other, 'brother' => HouseholdRole::Other, 'sister' => HouseholdRole::Other,
        'grandparent' => HouseholdRole::Other, 'grandchild' => HouseholdRole::Other, 'relative' => HouseholdRole::Other,
        'otherrelative' => HouseholdRole::Other, 'roommate' => HouseholdRole::Other,
    ];

    /**
     * The longest each value can be, with the name it goes by in a message.
     */
    private const array LIMITS = [
        'prefix' => ['The prefix', 32],
        'first_name' => ['The first name', 100],
        'middle_name' => ['The middle name', 100],
        'last_name' => ['The last name', 100],
        'suffix' => ['The suffix', 32],
        'organization_name' => ['The organization name', 255],
        'legacy_id' => ['The legacy ID', 255],
        'household_key' => ['The household ID', 255],
        'email' => ['The email address', 255],
        'phone' => ['The phone number', 32],
        'affiliation_legacy_id' => ['The organization\'s legacy ID', 255],
        'affiliation' => ['The organization\'s name', 255],
        'affiliation_title' => ['The title', 255],
    ];

    private const array ADDRESS_LIMITS = [
        'line1' => ['The street address', 255],
        'line2' => ['The second address line', 255],
        'city' => ['The city', 120],
        'region' => ['The state or province', 64],
        'postal_code' => ['The postal code', 20],
    ];

    public function __construct(
        private readonly ImportValueParser $parser,
        private readonly OrganizationSettingsService $settings,
        private readonly MatchKeyService $matchKeys,
    ) {}

    /**
     * @param  array<string, string>  $fields  The row's value for each matched field. Blank is an empty string.
     */
    public function interpret(array $fields): ParsedRow
    {
        $issues = [];
        $field = fn (string $key): ?string => ($fields[$key] ?? '') === '' ? null : $fields[$key];

        $first = $field('first_name');
        $last = $field('last_name');
        $organization = $namedOrganization = $field('organization_name');
        $fullName = $field('full_name');
        $type = $this->type($field('type'), $first ?? $last ?? $fullName, $organization, $issues);

        if ($type === ConstituentType::Organization) {
            $organization ??= $fullName ?? trim("{$first} {$last}");
            $first = $last = null;

            if ($organization === '') {
                $issues[] = 'This row has no name.';
            }
        } else {
            if ($first === null && $last === null && $fullName !== null) {
                ['first' => $first, 'last' => $last] = $this->parser->name($fullName);
            }

            $organization = null;

            if ($first === null && $last === null) {
                $issues[] = 'This row has no name.';
            } elseif ($this->isHouseholdAlone($field)) {
                $issues[] = 'This row is a household, and names no person in it. A household is made with its people: give each person a row, with the same household ID to keep them together, and leave this one out.';
            } elseif (preg_match('/\s(&|and)\s/i', " {$first} ") === 1) {
                $issues[] = 'This row names two people. Give each person a row of their own, with the same household ID to keep them together. If it is an organization, say so in a type column.';
            }
        }

        ['kept' => $email, 'more' => $moreEmails] = $this->oneOf($field('email'), $field('other_emails'), mb_strtolower(...));
        ['kept' => $phone, 'more' => $morePhones] = $this->oneOf(
            $field('phone'),
            $field('other_phones'),
            fn (string $number): string => $this->matchKeys->phoneKey($number) ?? mb_strtolower($number),
        );

        if ($email !== null) {
            $email = mb_strtolower($email);

            if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                $issues[] = "\"{$email}\" is not an email address.";
            }
        }

        $values = [
            'type' => $type->value,
            'first_name' => $first,
            'last_name' => $last,
            'organization_name' => $organization,
            'prefix' => $type === ConstituentType::Individual ? $field('prefix') : null,
            'middle_name' => $type === ConstituentType::Individual ? $field('middle_name') : null,
            'suffix' => $type === ConstituentType::Individual ? $field('suffix') : null,
            'legacy_id' => $field('legacy_id'),
            'household_key' => $type === ConstituentType::Individual ? $field('household_key') : null,
            'household_role' => $type === ConstituentType::Individual ? $this->householdRole($field('household_role'), $issues) : null,
            'email' => $email,
            'phone' => $phone,
            // One of each is imported. A row that has more says so, and what they are is left where it was.
            'other_emails' => $moreEmails ? true : null,
            'other_phones' => $morePhones ? true : null,
            'address' => $this->address($field, $issues),
            'do_not_email' => $this->flag($field('do_not_email'), 'Do not email', $issues),
            'do_not_mail' => $this->flag($field('do_not_mail'), 'Do not mail', $issues),
            'do_not_call' => $this->flag($field('do_not_call'), 'Do not call', $issues),
            'deceased' => $type === ConstituentType::Individual && $this->flag($field('deceased'), 'Deceased', $issues),
            ...$type === ConstituentType::Individual
                ? $this->affiliation($field, $namedOrganization, $issues)
                : ['affiliation_legacy_id' => null, 'affiliation' => null, 'affiliation_role' => null, 'affiliation_title' => null],
        ];

        return new ParsedRow($values, [...$issues, ...$this->tooLong($values, self::LIMITS)]);
    }

    /**
     * Whether a row is a household and not one of its people: its type says
     * so, and all it gives is a household's name, such as Vale Household.
     *
     * @param  callable(string): ?string  $field
     */
    private function isHouseholdAlone(callable $field): bool
    {
        return in_array($this->parser->key((string) $field('type')), self::HOUSEHOLD, true)
            && $field('first_name') === null
            && preg_match('/\b(household|family)\b/i', "{$field('last_name')} {$field('full_name')}") === 1;
    }

    /**
     * The name a row's constituent goes by, for a message about the row.
     *
     * @param  array<string, mixed>  $values
     */
    public function name(array $values): string
    {
        return trim((string) ($values['organization_name'] ?? "{$values['first_name']} {$values['last_name']}"));
    }

    /**
     * @param  list<string>  $issues
     */
    private function type(?string $stated, ?string $personName, ?string $organizationName, array &$issues): ConstituentType
    {
        if ($stated !== null) {
            $key = $this->parser->key($stated);

            if (in_array($key, self::ORGANIZATION, true)) {
                return ConstituentType::Organization;
            }

            if (! in_array($key, self::INDIVIDUAL, true)) {
                $issues[] = "\"{$stated}\" is not a type DonorOS knows. Use individual or organization.";
            }

            return ConstituentType::Individual;
        }

        return $personName === null && $organizationName !== null ? ConstituentType::Organization : ConstituentType::Individual;
    }

    /**
     * The role a row gives a person in their household. A row that gives
     * none is not guessed at, whatever else it says.
     *
     * @param  list<string>  $issues
     */
    private function householdRole(?string $stated, array &$issues): ?string
    {
        if ($stated === null) {
            return null;
        }

        $role = self::HOUSEHOLD_ROLES[$this->parser->key($stated)] ?? null;

        if ($role === null) {
            $issues[] = "\"{$stated}\" is not a role in a household DonorOS knows. Use primary, spouse, child, or other.";
        }

        return $role?->value;
    }

    /**
     * The organization a person's row names, by its legacy ID or by its
     * name, and what they are there. An organization's name on a person's
     * row is theirs, as in a file with one column for both, unless it is
     * the name of a household, which some systems keep in that column. A
     * role or a title with no organization says nothing that can be kept.
     *
     * @param  callable(string): ?string  $field
     * @param  list<string>  $issues
     * @return array{affiliation_legacy_id: string|null, affiliation: string|null, affiliation_role: string|null, affiliation_title: string|null}
     */
    private function affiliation(callable $field, ?string $namedOrganization, array &$issues): array
    {
        $legacyId = $field('affiliation_legacy_id');
        $isHousehold = $namedOrganization !== null && preg_match('/\b(household|family)$/i', $namedOrganization) === 1;
        $name = $field('affiliation') ?? ($isHousehold ? null : $namedOrganization);

        if ($legacyId === null && $name === null) {
            return ['affiliation_legacy_id' => null, 'affiliation' => null, 'affiliation_role' => null, 'affiliation_title' => null];
        }

        $stated = $field('affiliation_role');
        $role = $stated === null ? AffiliationRole::Contact : (self::AFFILIATION_ROLES[$this->parser->key($stated)] ?? null);

        if ($role === null) {
            $issues[] = "\"{$stated}\" is not a role at an organization DonorOS knows. Use employee, board member, owner, DAF advisor, contact, or other. A job title belongs in a title column.";
        }

        return [
            'affiliation_legacy_id' => $legacyId,
            'affiliation' => $name,
            'affiliation_role' => $role?->value,
            'affiliation_title' => $field('affiliation_title'),
        ];
    }

    /**
     * @param  callable(string): ?string  $field
     * @param  list<string>  $issues
     * @return array{line1: string, line2: string|null, city: string|null, region: string|null, postal_code: string|null, country: string}|null
     */
    private function address(callable $field, array &$issues): ?array
    {
        $line1 = $field('address_line1');
        $rest = [$field('address_line2'), $field('city'), $field('region'), $field('postal_code')];

        if ($line1 === null && array_filter($rest) === []) {
            return null;
        }

        $country = $this->settings->current()->country;

        if ($field('country') !== null) {
            $country = $this->parser->country((string) $field('country'));

            if ($country === null) {
                $issues[] = "\"{$field('country')}\" is not a country DonorOS knows. Use a two-letter code, such as US or CA.";

                return null;
            }
        }

        if ($line1 === null) {
            $issues[] = 'The address has no street address. Add one, or leave the address columns out of the import.';

            return null;
        }

        $region = $field('region');
        $postalCode = $field('postal_code');

        $address = [
            'line1' => $line1,
            'line2' => $field('address_line2'),
            'city' => $field('city'),
            'region' => $region !== null && mb_strlen($region) === 2 ? mb_strtoupper($region) : $region,
            'postal_code' => $postalCode === null ? null : $this->parser->postalCode($postalCode, $country),
            'country' => $country,
        ];

        array_push($issues, ...$this->tooLong($address, self::ADDRESS_LIMITS));

        return $address;
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  array<string, array{string, int}>  $limits
     * @return list<string>
     */
    private function tooLong(array $values, array $limits): array
    {
        $issues = [];

        foreach ($limits as $key => [$name, $limit]) {
            if (is_string($values[$key] ?? null) && mb_strlen($values[$key]) > $limit) {
                $issues[] = "{$name} can be at most {$limit} characters.";
            }
        }

        return $issues;
    }

    /**
     * The one email address or phone number a row brings over, and whether
     * it gives another that is not the same. The main field's value is
     * brought over, or, when it is blank, the first of the others. Those
     * may be several to a value, separated by commas, semicolons, or line
     * breaks.
     *
     * @param  Closure(string): string  $comparedAs  What a value comes to when two are compared.
     * @return array{kept: string|null, more: bool}
     */
    private function oneOf(?string $main, ?string $others, Closure $comparedAs): array
    {
        $values = array_values(array_filter(
            [$main, ...array_map(trim(...), preg_split('/[,;\r\n]+/', $others ?? '') ?: [])],
            fn (?string $value): bool => $value !== null && $value !== '',
        ));
        $kept = $values[0] ?? null;

        if ($kept === null) {
            return ['kept' => null, 'more' => false];
        }

        $keptAs = $comparedAs($kept);

        foreach (array_slice($values, 1) as $value) {
            if ($comparedAs($value) !== $keptAs) {
                return ['kept' => $kept, 'more' => true];
            }
        }

        return ['kept' => $kept, 'more' => false];
    }

    /**
     * @param  list<string>  $issues
     */
    private function flag(?string $value, string $label, array &$issues): bool
    {
        if ($value === null) {
            return false;
        }

        $answer = $this->parser->boolean($value);

        if ($answer === null) {
            $issues[] = "\"{$value}\" under {$label} is not yes or no.";
        }

        return $answer ?? false;
    }
}
