<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Enums\ConstituentType;
use App\Enums\GiftEntryType;
use App\Enums\ImportRowStatus;
use App\Enums\MatchKeyKind;
use App\Enums\ReversalReason;
use App\Models\Address;
use App\Models\Constituent;
use App\Models\ConstituentMatchKey;
use App\Models\Gift;
use App\Models\Household;
use App\Models\ImportRunRow;
use App\Models\Interaction;
use App\Services\Constituents\MatchKeyService;
use App\Services\Imports\Data\ConstituentMatch;
use App\Services\Imports\Data\GiftMatch;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * Finds the record on file that a row describes.
 *
 * A legacy ID names one record and settles the question. Without one, a
 * constituent is the same when the email and the name agree, or the name
 * and the postal code, and an organization when its name does. A gift is
 * the same when the donor, the date, and the amount agree, and a refund
 * when the gift it refunds, the date, and the amount do. A note is the
 * same only by its legacy ID.
 *
 * A legacy ID is looked for under the name its run keeps identifiers
 * under, so that the same number from two systems names two records.
 */
final class ImportMatcher
{
    /**
     * The source that the legacy IDs of an uploaded file are kept under in
     * `external_references`.
     */
    public const string SOURCE = 'legacy_import';

    /**
     * The name the identifiers of another system are kept under, from the
     * key of the source that reads it.
     */
    public static function sourceFor(string $key): string
    {
        return self::SOURCE.':'.$key;
    }

    /**
     * Whether a name is one legacy IDs can be kept under: an uploaded
     * file's, or a system's.
     */
    public static function isSource(string $source): bool
    {
        return preg_match('/^'.self::SOURCE.'(:[a-z][a-z0-9_]{0,31})?$/', $source) === 1;
    }

    public function __construct(
        private readonly MatchKeyService $keys,
    ) {}

    /**
     * The constituent on file a row describes: the one with its legacy ID,
     * or failing that one with its name and email address, an organization
     * with its name, or a person with its name in its postal code.
     *
     * A row with a legacy ID of its own is not the record that carries
     * another ID from the same source: two people of one name in one
     * postal code are two people when their source numbers them apart. Such
     * a row is taken for a record its source has not numbered, if one
     * resembles it. Otherwise the record it resembles comes back marked as
     * having another ID, for a note to say whom the row looks like.
     *
     * @param  array<string, mixed>  $values  A constituent row as `ConstituentRowInterpreter` read it.
     * @param  string  $source  The name the run keeps identifiers under.
     */
    public function constituent(array $values, string $source): ?ConstituentMatch
    {
        $legacyId = $values['legacy_id'] ?? null;

        if (is_string($legacyId)) {
            $match = $this->byLegacyId(Constituent::query(), $source, $legacyId)->first();

            if ($match !== null) {
                return new ConstituentMatch($match, 'legacy ID', isCertain: true);
            }
        }

        $lookAlike = null;

        foreach ($this->resemblances($values) as [$by, $candidates, $only]) {
            $match = $this->resembling($candidates, $by, is_string($legacyId) ? $source : null, $only);

            if ($match !== null && ! $match->hasAnotherId) {
                return $match;
            }

            $lookAlike ??= $match;
        }

        return $lookAlike;
    }

    /**
     * The ways a row can resemble a record on file, in the order they are
     * tried: what the two share, the records to look among, and what a
     * record must also pass once it is read.
     *
     * @param  array<string, mixed>  $values
     * @return list<array{string, Builder<Constituent>, (Closure(Constituent): bool)|null}>
     */
    private function resemblances(array $values): array
    {
        $name = $this->nameKey($values);
        $email = $values['email'] ?? null;
        $sameName = fn (Constituent $constituent): bool => $this->nameKey($constituent->only(['first_name', 'last_name', 'organization_name'])) === $name;
        $resemblances = [];

        if (is_string($email)) {
            $resemblances[] = [
                'email and name',
                Constituent::query()->whereHas('emailAddresses', fn (Builder $query) => $query->where('email', $email)),
                $sameName,
            ];
        }

        if ($values['type'] === ConstituentType::Organization->value) {
            $resemblances[] = [
                'name',
                Constituent::query()
                    ->where('type', ConstituentType::Organization)
                    ->whereRaw('lower(organization_name) = ?', [mb_strtolower((string) $values['organization_name'])]),
                null,
            ];

            return $resemblances;
        }

        $postalCode = $this->postalKey($values['address']['postal_code'] ?? null);

        if ($postalCode === null || $name === '') {
            return $resemblances;
        }

        $resemblances[] = $this->keys->isBuilt()
            ? [
                'name and postal code',
                Constituent::query()
                    ->where('type', ConstituentType::Individual)
                    ->whereIn('id', ConstituentMatchKey::query()
                        ->select('constituent_id')
                        ->where('kind', MatchKeyKind::NamePostal)
                        ->where('key', $this->keys->namePostalKey($name, $postalCode))),
                null,
            ]
            : [
                'name and postal code',
                $this->individualsBeforeKeys($values),
                fn (Constituent $constituent): bool => $this->nameKey($constituent->only(['first_name', 'last_name'])) === $name
                    && $this->hasPostalCode($constituent, $postalCode),
            ];

        return $resemblances;
    }

    /**
     * The earliest of the records a row resembles. A row with a legacy ID
     * of its own takes one its source has not numbered before one it has.
     *
     * @param  Builder<Constituent>  $candidates
     * @param  string|null  $numberedBy  The source of the row's own legacy ID, when it has one.
     * @param  (Closure(Constituent): bool)|null  $only  What a record must also pass, once it is read.
     */
    private function resembling(Builder $candidates, string $by, ?string $numberedBy, ?Closure $only): ?ConstituentMatch
    {
        $candidates = $candidates
            ->when($numberedBy !== null, fn (Builder $query) => $query
                ->withExists(['externalReferences as has_another_id' => fn (Builder $query) => $query->where('source', $numberedBy)])
                ->orderBy('has_another_id'))
            ->orderBy('id');

        $match = $only === null ? $candidates->first() : $candidates->get()->first($only);

        return $match === null ? null : new ConstituentMatch(
            $match,
            $by,
            hasAnotherId: $numberedBy !== null && (bool) $match->getAttribute('has_another_id'),
        );
    }

    /**
     * The people of a row's surname, to be compared by name and postal
     * code as they are read. An installation that had constituents before
     * match keys existed builds them once, on the queue. Until it has, the
     * keys do not yet hold everyone, and this reads every constituent of
     * the surname.
     *
     * @param  array<string, mixed>  $values
     * @return Builder<Constituent>
     */
    private function individualsBeforeKeys(array $values): Builder
    {
        return Constituent::query()
            ->where('type', ConstituentType::Individual)
            ->when(
                is_string($values['last_name'] ?? null),
                fn (Builder $query) => $query->whereRaw('lower(last_name) = ?', [mb_strtolower((string) $values['last_name'])]),
                fn (Builder $query) => $query->whereRaw('lower(first_name) = ?', [mb_strtolower((string) $values['first_name'])]),
            );
    }

    /**
     * What makes a constituent row the same as another row of its file, in
     * the order the matches are tried.
     *
     * @param  array<string, mixed>  $values
     * @return list<string>
     */
    public function constituentKeys(array $values): array
    {
        $name = $this->nameKey($values);
        $postalCode = $this->postalKey($values['address']['postal_code'] ?? null);

        return array_values(array_filter([
            is_string($values['legacy_id'] ?? null) ? "id:{$values['legacy_id']}" : null,
            is_string($values['email'] ?? null) ? "email:{$values['email']}:{$name}" : null,
            $values['type'] === ConstituentType::Organization->value ? "organization:{$name}" : null,
            $values['type'] === ConstituentType::Individual->value && $postalCode !== null ? "postal:{$postalCode}:{$name}" : null,
        ]));
    }

    /**
     * The organization a person's row says they belong to: the one its
     * legacy ID names, or, when it gives none, the only one with its name.
     * A reason comes back when there is no such organization, or no telling
     * which. Null when the row names none.
     *
     * @param  array<string, mixed>  $values  A constituent row as `ConstituentRowInterpreter` read it.
     * @param  string  $source  The name the run keeps identifiers under.
     */
    public function affiliatedOrganization(array $values, string $source): Constituent|string|null
    {
        $legacyId = $values['affiliation_legacy_id'] ?? null;
        $name = $values['affiliation'] ?? null;

        if (is_string($legacyId)) {
            $organization = $this->constituentByLegacyId($legacyId, $source);

            return $organization?->isOrganization() === true ? $organization : 'Their organization, '.(is_string($name) ? $name : "\"{$legacyId}\"").', is not on file.';
        }

        if (! is_string($name)) {
            return null;
        }

        $organizations = Constituent::query()
            ->where('type', ConstituentType::Organization)
            ->whereRaw('lower(organization_name) = ?', [mb_strtolower($name)])
            ->limit(2)
            ->get();

        return match ($organizations->count()) {
            1 => $organizations->sole(),
            0 => "Their organization, {$name}, is not on file.",
            default => "More than one organization is named {$name}.",
        };
    }

    /**
     * What makes an earlier row of the file the organization a person's row
     * names: a key `constituentKeys()` gives that row.
     *
     * @param  array<string, mixed>  $values
     */
    public function affiliatedOrganizationKey(array $values): ?string
    {
        return match (true) {
            is_string($values['affiliation_legacy_id'] ?? null) => "id:{$values['affiliation_legacy_id']}",
            is_string($values['affiliation'] ?? null) => 'organization:'.$this->nameKey(['organization_name' => $values['affiliation']]),
            default => null,
        };
    }

    /**
     * The household a legacy household ID names, if one has been imported.
     */
    public function household(string $legacyId, string $source): ?Household
    {
        return $this->byLegacyId(Household::query(), $source, $legacyId)->first();
    }

    /**
     * Who gave a gift: the constituent the row's legacy ID names, or the
     * one with its email address. A reason comes back when there is no such
     * constituent, or more than one.
     *
     * @param  array<string, mixed>  $values  A gift row as `GiftRowInterpreter` read it.
     * @param  string  $source  The name the run keeps identifiers under.
     * @param  bool  $byIdAlone  Whether a legacy ID that names no one on file is the end of it. A migration takes only the ID, so that a gift never goes to someone who merely shares the donor's email address.
     */
    public function donor(array $values, string $source, bool $byIdAlone = false): Constituent|string
    {
        $legacyId = $values['constituent_legacy_id'] ?? null;
        $email = $values['email'] ?? null;

        if (is_string($legacyId)) {
            $donor = $this->byLegacyId(Constituent::query(), $source, $legacyId)->first();

            if ($donor !== null) {
                return $donor;
            }

            if (! is_string($email) || $byIdAlone) {
                return "No constituent has the legacy ID \"{$legacyId}\". Import constituents first, or correct the ID.";
            }
        }

        if (! is_string($email)) {
            return 'This row does not say who gave: it has no legacy ID and no email address.';
        }

        $donors = Constituent::query()
            ->whereHas('emailAddresses', fn (Builder $query) => $query->where('email', $email))
            ->orderBy('id')
            ->get();

        if ($donors->count() > 1 && (is_string($values['first_name'] ?? null) || is_string($values['last_name'] ?? null))) {
            $name = $this->nameKey($values);
            $donors = $donors->filter(fn (Constituent $donor): bool => $this->nameKey($donor->only(['first_name', 'last_name'])) === $name)->values();
        }

        return match ($donors->count()) {
            1 => $donors->sole(),
            0 => is_string($legacyId)
                ? "No constituent has the legacy ID \"{$legacyId}\" or the email address {$email}. Import constituents first, or correct the row."
                : "No constituent has the email address {$email}. Import constituents first, or correct the address.",
            default => "More than one constituent has the email address {$email}. Add their legacy ID, or their first and last name, to tell them apart.",
        };
    }

    /**
     * The gift on file a row describes. A row with a legacy ID of its own
     * is not the gift that carries another ID from the same source: two
     * gifts of one amount on one day are two gifts when their source
     * numbers them apart. For the same reason a gift with no ID from the
     * source is the gift of one such row, and the check says which row it
     * is checking, so that the next finds the gift taken.
     *
     * @param  array<string, mixed>  $values
     * @param  string  $source  The name the run keeps identifiers under.
     * @param  ImportRunRow|null  $checking  The row a check is reading, where a check asks.
     */
    public function gift(Constituent $donor, array $values, string $source, ?ImportRunRow $checking = null): ?GiftMatch
    {
        $legacyId = $values['legacy_gift_id'] ?? null;

        if (is_string($legacyId)) {
            $match = $this->byLegacyId(Gift::query(), $source, $legacyId)->first();

            if ($match !== null) {
                return new GiftMatch($match, isCertain: true);
            }
        }

        $checkNumber = $values['check_number'] ?? null;

        $match = Gift::query()
            ->posted()
            ->where('entry_type', GiftEntryType::Gift)
            ->where('donor_id', $donor->id)
            ->whereDate('gift_date', (string) $values['gift_date'])
            ->where('amount_cents', (int) $values['amount_cents'])
            ->when(is_string($checkNumber), fn (Builder $query) => $query->where(fn (Builder $query) => $query
                ->whereNull('check_number')
                ->orWhere('check_number', $checkNumber)))
            ->when(is_string($legacyId), fn (Builder $query) => $this->numberedApart($query, $source, (string) $legacyId, $checking))
            ->orderBy('id')
            ->first();

        return $match === null ? null : new GiftMatch($match);
    }

    /**
     * Leave out the entries a row with a legacy ID of its own cannot be:
     * one that carries an ID from the row's source, and, while a run is
     * checked, one that an earlier row of the run with another ID is taken
     * for. The import keeps that row's ID with the entry, so the entry
     * will carry one by the time this row is imported.
     *
     * @param  Builder<Gift>  $query
     * @return Builder<Gift>
     */
    private function numberedApart(Builder $query, string $source, string $legacyId, ?ImportRunRow $checking): Builder
    {
        return $query
            ->whereDoesntHave('externalReferences', fn (Builder $query) => $query->where('source', $source))
            ->when($checking !== null, fn (Builder $query) => $query->whereNotExists(fn (QueryBuilder $taken) => $taken
                ->from('import_run_rows')
                ->whereColumn('import_run_rows.gift_id', 'gifts.id')
                ->where('import_run_rows.import_run_id', $checking?->import_run_id)
                ->where('import_run_rows.row_number', '<', $checking?->row_number)
                ->where('import_run_rows.status', ImportRowStatus::Match)
                ->whereNotNull('import_run_rows.source_id')
                ->where('import_run_rows.source_id', '<>', ImportRunRow::sourceId($legacyId))));
    }

    /**
     * The constituent with a legacy ID, and no other way of finding one.
     */
    public function constituentByLegacyId(string $legacyId, string $source): ?Constituent
    {
        return $this->byLegacyId(Constituent::query(), $source, $legacyId)->first();
    }

    /**
     * The gift a refund names by its legacy ID: a posted gift, and never
     * the reversal of one.
     */
    public function refunded(string $legacyId, string $source): ?Gift
    {
        return $this->byLegacyId(Gift::query()->posted()->where('entry_type', GiftEntryType::Gift), $source, $legacyId)->first();
    }

    /**
     * The entry on file that a refund row describes: the one with the
     * row's own legacy ID, or failing that a refund of the same gift on
     * the same date for the same amount that carries no identifier from
     * the row's own source.
     *
     * @param  Gift|null  $refunded  The gift the row refunds, when it is on file.
     * @param  array<string, mixed>  $values
     * @param  ImportRunRow|null  $checking  The row a check is reading, where a check asks.
     */
    public function refund(?Gift $refunded, array $values, string $source, ?ImportRunRow $checking = null): ?GiftMatch
    {
        $legacyId = $values['legacy_gift_id'] ?? null;

        if (is_string($legacyId)) {
            $match = $this->byLegacyId(Gift::query(), $source, $legacyId)->first();

            if ($match !== null) {
                return new GiftMatch($match, isCertain: true);
            }
        }

        if ($refunded === null) {
            return null;
        }

        $match = Gift::query()
            ->posted()
            ->where('entry_type', GiftEntryType::Reversal)
            ->where('reverses_gift_id', $refunded->id)
            ->where('reversal_reason', ReversalReason::Refund)
            ->whereDate('gift_date', (string) $values['gift_date'])
            ->where('amount_cents', (int) $values['amount_cents'])
            ->when(is_string($legacyId), fn (Builder $query) => $this->numberedApart($query, $source, (string) $legacyId, $checking))
            ->orderBy('id')
            ->first();

        return $match === null ? null : new GiftMatch($match);
    }

    /**
     * The note with a legacy ID. Nothing else makes two notes the same.
     */
    public function note(string $legacyId, string $source): ?Interaction
    {
        return $this->byLegacyId(Interaction::query(), $source, $legacyId)->first();
    }

    /**
     * @template TModel of Constituent|Household|Gift|Interaction
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    private function byLegacyId(Builder $query, string $source, string $legacyId): Builder
    {
        return $query
            ->whereHas('externalReferences', fn (Builder $query) => $query->where('source', $source)->where('external_id', $legacyId))
            ->orderBy('id');
    }

    /**
     * A row's name as the duplicate finder compares names, so that the two
     * agree on what the same name is.
     *
     * @param  array<string, mixed>  $values
     */
    private function nameKey(array $values): string
    {
        return isset($values['organization_name'])
            ? $this->keys->nameKey((string) $values['organization_name'])
            : $this->keys->nameKey((string) ($values['first_name'] ?? ''), (string) ($values['last_name'] ?? ''));
    }

    /**
     * A postal code as it is compared: its first five letters and digits.
     */
    private function postalKey(mixed $postalCode): ?string
    {
        return is_string($postalCode) ? $this->keys->postalKey($postalCode) : null;
    }

    private function hasPostalCode(Constituent $constituent, string $postalKey): bool
    {
        return Address::query()
            ->where(fn (Builder $query) => $query
                ->where('constituent_id', $constituent->id)
                ->when($constituent->household_id !== null, fn (Builder $query) => $query->orWhere('household_id', $constituent->household_id)))
            ->pluck('postal_code')
            ->contains(fn (?string $postalCode): bool => $this->postalKey($postalCode) === $postalKey);
    }
}
