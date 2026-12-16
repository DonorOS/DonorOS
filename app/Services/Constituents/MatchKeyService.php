<?php

declare(strict_types=1);

namespace App\Services\Constituents;

use App\Enums\MatchKeyKind;
use App\Models\Address;
use App\Models\Constituent;
use App\Models\ConstituentMatchKey;
use App\Models\Household;
use App\Services\Organization\OrganizationSettingsService;
use Illuminate\Support\Str;

/**
 * Keeps each constituent's match keys: what their name and contact details
 * come to once spelling, spacing, and punctuation are set aside (RFC 001,
 * section 1). Two records for one person share a key.
 *
 * The keys are derived, and are written here and nowhere else. An action
 * that changes a name, an email address, a phone number, an address, or who
 * belongs to a household calls `refresh()` in its own transaction.
 */
final class MatchKeyService
{
    /**
     * The longest key the column holds. A longer one is kept as its hash.
     */
    private const int KEY_LENGTH = 191;

    /**
     * A phone number with fewer digits than this is not compared.
     */
    private const int PHONE_DIGITS = 7;

    /**
     * How a street type or a direction is written in a key.
     */
    private const array STREET_WORDS = [
        'street' => 'st', 'str' => 'st',
        'avenue' => 'ave', 'av' => 'ave',
        'road' => 'rd',
        'drive' => 'dr',
        'boulevard' => 'blvd', 'boul' => 'blvd',
        'lane' => 'ln',
        'court' => 'ct',
        'place' => 'pl',
        'terrace' => 'ter', 'terr' => 'ter',
        'circle' => 'cir',
        'highway' => 'hwy',
        'parkway' => 'pkwy',
        'square' => 'sq',
        'trail' => 'trl',
        'north' => 'n', 'south' => 's', 'east' => 'e', 'west' => 'w',
        'northeast' => 'ne', 'northwest' => 'nw', 'southeast' => 'se', 'southwest' => 'sw',
    ];

    /**
     * Words that begin the part of an address naming a unit within it.
     */
    private const array UNIT_WORDS = ['apt', 'apartment', 'unit', 'suite', 'ste', 'fl', 'floor', 'rm', 'room', 'bldg', 'building', 'lot'];

    /**
     * The digit a consonant has in a last name's sound. Consonants that
     * sound alike share one. A vowel, an H, and a W have none.
     */
    private const array SOUNDS = [
        'b' => '1', 'f' => '1', 'p' => '1', 'v' => '1',
        'c' => '2', 'g' => '2', 'j' => '2', 'k' => '2', 'q' => '2', 's' => '2', 'x' => '2', 'z' => '2',
        'd' => '3', 't' => '3',
        'l' => '4',
        'm' => '5', 'n' => '5',
        'r' => '6',
    ];

    /**
     * How many characters a last name's sound has: its first letter and
     * three digits.
     */
    private const int SOUND_LENGTH = 4;

    public function __construct(
        private readonly OrganizationSettingsService $organization,
    ) {}

    /**
     * Whether every constituent on file has its keys. Until then a search
     * for duplicates would miss the ones not yet reached.
     */
    public function isBuilt(): bool
    {
        return $this->organization->current()->match_keys_built_at !== null;
    }

    /**
     * Work out a constituent's keys again and store what changed. Call it
     * from the action that made the change, inside its transaction.
     */
    public function refresh(Constituent $constituent): void
    {
        $current = Constituent::query()
            ->with(['emailAddresses', 'phoneNumbers', 'addresses', 'household.addresses'])
            ->whereKey($constituent->getKey())
            ->first();

        if ($current === null) {
            return;
        }

        $wanted = [];

        foreach ($this->keysFor($current) as $key) {
            $wanted["{$key['kind']->value}\n{$key['key']}"] = $key;
        }

        $stale = [];

        foreach (ConstituentMatchKey::query()->where('constituent_id', $current->id)->get() as $stored) {
            $index = "{$stored->kind->value}\n{$stored->key}";

            if (isset($wanted[$index])) {
                unset($wanted[$index]);
            } else {
                $stale[] = $stored->id;
            }
        }

        if ($stale !== []) {
            ConstituentMatchKey::query()->whereKey($stale)->delete();
        }

        if ($wanted !== []) {
            ConstituentMatchKey::query()->insert(array_map(fn (array $key): array => [
                'constituent_id' => $current->id,
                'kind' => $key['kind']->value,
                'key' => $key['key'],
            ], array_values($wanted)));
        }
    }

    /**
     * Refresh every member of a household, whose address is theirs too.
     */
    public function refreshHousehold(Household $household): void
    {
        foreach ($household->members()->orderBy('id')->get() as $member) {
            $this->refresh($member);
        }
    }

    /**
     * The keys a constituent should have, from the relations loaded on it
     * or read now: one for each email address, phone number, and address,
     * alone and with the name.
     *
     * @return list<array{kind: MatchKeyKind, key: string}>
     */
    public function keysFor(Constituent $constituent): array
    {
        $constituent->loadMissing(['emailAddresses', 'phoneNumbers', 'addresses', 'household.addresses']);

        $name = $constituent->isOrganization()
            ? $this->nameKey($constituent->organization_name)
            : $this->nameKey($constituent->first_name, $constituent->last_name);

        $keys = [];

        foreach ($constituent->emailAddresses as $email) {
            $address = mb_strtolower(trim($email->email));

            if ($address === '') {
                continue;
            }

            $keys[] = [MatchKeyKind::Email, $address];
            $keys[] = [MatchKeyKind::EmailName, $name === '' ? null : "{$name}|{$address}"];
        }

        foreach ($constituent->phoneNumbers as $phone) {
            $digits = $this->phoneKey($phone->number);

            if ($digits === null) {
                continue;
            }

            $keys[] = [MatchKeyKind::Phone, $digits];
            $keys[] = [MatchKeyKind::PhoneName, $name === '' ? null : "{$name}|{$digits}"];
        }

        /** @var iterable<Address> $addresses */
        $addresses = $constituent->addresses->concat($constituent->household->addresses ?? []);

        foreach ($addresses as $address) {
            if ($name === '') {
                break;
            }

            $postal = $this->postalKey($address->postal_code);
            $street = $this->streetKey($address->line1);

            $keys[] = [MatchKeyKind::NamePostal, $postal === null ? null : $this->namePostalKey($name, $postal)];
            $keys[] = [MatchKeyKind::NameStreet, $street === null ? null : "{$name}|{$street}"];
            $keys[] = [MatchKeyKind::Phonetic, $constituent->isIndividual()
                ? $this->phoneticKey($constituent->first_name, $constituent->last_name, $address->postal_code)
                : null];
        }

        $unique = [];

        foreach ($keys as [$kind, $key]) {
            if ($key === null) {
                continue;
            }

            $key = $this->stored($key);

            $unique["{$kind->value}\n{$key}"] = ['kind' => $kind, 'key' => $key];
        }

        return array_values($unique);
    }

    /**
     * The key a name comes to with a postal code, as `NamePostal` keeps
     * it, from what `nameKey()` and `postalKey()` gave.
     */
    public function namePostalKey(string $name, string $postal): string
    {
        return $this->stored("{$name}|{$postal}");
    }

    /**
     * A name as it is compared: its parts in lower case, with only their
     * letters and digits. "Mary-Anne O'Neil" and "maryanne oneil" are one.
     */
    public function nameKey(?string ...$parts): string
    {
        return $this->compact(implode(' ', array_filter($parts, fn (?string $part): bool => $part !== null)));
    }

    /**
     * A postal code as it is compared: its first five letters and digits.
     */
    public function postalKey(?string $postalCode): ?string
    {
        $key = mb_substr($this->compact((string) $postalCode), 0, 5);

        return $key === '' ? null : $key;
    }

    /**
     * A phone number as it is compared: its digits, without an extension
     * and without the leading 1 of an eleven-digit number.
     */
    public function phoneKey(?string $number): ?string
    {
        $number = (string) preg_replace('/\s*(?:x|ext\.?|#)\s*\d+\s*$/i', '', (string) $number);
        $digits = (string) preg_replace('/\D+/', '', $number);

        if (strlen($digits) === 11 && $digits[0] === '1') {
            $digits = substr($digits, 1);
        }

        return strlen($digits) < self::PHONE_DIGITS ? null : $digits;
    }

    /**
     * The first line of an address as it is compared: in lower case, with
     * street types and directions written one way and the unit left out.
     * "123 North Main Street, Apt 4" and "123 N. Main St" are one.
     */
    public function streetKey(?string $line): ?string
    {
        $line = (string) preg_replace('/[.\']/', '', mb_strtolower(Str::ascii((string) $line)));

        if (preg_match('/^\s*(?:po|p o|post office)\s*box\s*([a-z0-9]+)/', $line, $box) === 1) {
            return "po box {$box[1]}";
        }

        $words = [];

        foreach (preg_split('/[^a-z0-9#]+/', str_replace('#', ' # ', $line), flags: PREG_SPLIT_NO_EMPTY) ?: [] as $position => $word) {
            if ($position > 0 && ($word === '#' || in_array($word, self::UNIT_WORDS, true))) {
                break;
            }

            if ($word !== '#') {
                $words[] = self::STREET_WORDS[$word] ?? $word;
            }
        }

        return $words === [] ? null : implode(' ', $words);
    }

    /**
     * How a person's name sounds, for names that are spelled differently:
     * the sound of the last name, the first initial, and the postal code.
     * "Katherine Smyth" and "Kathy Smith" in one postal code are one.
     */
    public function phoneticKey(?string $firstName, ?string $lastName, ?string $postalCode): ?string
    {
        $sound = $this->sound((string) $lastName);
        $initial = mb_substr($this->compact(Str::ascii((string) $firstName)), 0, 1);
        $postal = $this->postalKey($postalCode);

        return $sound === null || $initial === '' || $postal === null ? null : "{$sound}|{$initial}|{$postal}";
    }

    /**
     * A last name's Soundex code: its first letter, then a digit for each
     * of the next three consonant sounds, with zeros where the name runs
     * out. "Smyth" and "Smith" are both S530. The first letter is kept as
     * it is, so "Farouk" (F620) and "Varga" (V620) stay apart.
     *
     * Consonants that sound alike count once when they stand together or
     * have only an H or a W between them, and twice either side of a vowel.
     *
     * It is worked out here and by no function of PHP's or the database's,
     * because a stored key must come to the same value wherever it is
     * worked out again.
     */
    private function sound(string $lastName): ?string
    {
        $letters = (string) preg_replace('/[^a-z]+/', '', strtolower(Str::ascii($lastName)));

        if ($letters === '') {
            return null;
        }

        $code = strtoupper($letters[0]);
        $last = self::SOUNDS[$letters[0]] ?? null;

        foreach (str_split(substr($letters, 1)) as $letter) {
            if (strlen($code) === self::SOUND_LENGTH) {
                break;
            }

            $digit = self::SOUNDS[$letter] ?? null;

            if ($digit === null) {
                $last = $letter === 'h' || $letter === 'w' ? $last : null;

                continue;
            }

            if ($digit !== $last) {
                $code .= $digit;
            }

            $last = $digit;
        }

        return str_pad($code, self::SOUND_LENGTH, '0');
    }

    /**
     * A value in lower case with only its letters and digits.
     */
    /**
     * A key as the table holds it: as it is, or as its hash when it is
     * longer than the column.
     */
    private function stored(string $key): string
    {
        return mb_strlen($key) > self::KEY_LENGTH ? 'sha256:'.hash('sha256', $key) : $key;
    }

    private function compact(string $value): string
    {
        return (string) preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower($value));
    }
}
