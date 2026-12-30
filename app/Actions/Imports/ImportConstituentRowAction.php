<?php

declare(strict_types=1);

namespace App\Actions\Imports;

use App\Actions\Addresses\Data\AddressData;
use App\Actions\Addresses\ManageAddressesAction;
use App\Actions\Affiliations\Data\AffiliationData;
use App\Actions\Affiliations\ManageAffiliationsAction;
use App\Actions\Constituents\CreateConstituentAction;
use App\Actions\Constituents\Data\ConstituentData;
use App\Actions\Constituents\SyncPrimaryContactAction;
use App\Actions\Constituents\UpdateConstituentAction;
use App\Actions\Households\ManageHouseholdMembersAction;
use App\Actions\Imports\Data\ImportRowOutcome;
use App\Enums\AffiliationRole;
use App\Enums\ConstituentType;
use App\Enums\DuplicatePolicy;
use App\Enums\HouseholdRole;
use App\Enums\ImportRowStatus;
use App\Exceptions\InvariantViolationException;
use App\Models\Address;
use App\Models\Constituent;
use App\Models\ImportRun;
use App\Models\ImportRunRow;
use App\Services\Imports\Data\ConstituentMatch;
use App\Services\Imports\ImportMatcher;
use App\Services\Imports\ImportValueParser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Imports one row of a constituent file through the same actions the
 * workspace uses: the person or organization, their household, how to
 * reach them, and their address.
 *
 * A row that matches a constituent on file is skipped, used to fill in
 * what that record leaves blank, or imported beside it, as the run was
 * told. Nothing on file is ever replaced.
 *
 * A row that is taken for a constituent on file leaves its legacy ID with
 * that constituent, so that the rows that name it later, such as their
 * gifts, find them.
 *
 * The people of a household arrive in whatever order the rows are in. The
 * one whose row says they are its primary member becomes so when they
 * arrive, and a person whose row gives no role comes in as another member.
 *
 * A person whose row names an organization is given their role there when
 * the organization is on file. When it is not, they are imported without
 * it, and what became of the row says so. No organization is made of a
 * name on a person's row.
 */
final class ImportConstituentRowAction
{
    public function __construct(
        private readonly ImportMatcher $matcher,
        private readonly ImportValueParser $parser,
        private readonly CreateConstituentAction $create,
        private readonly UpdateConstituentAction $update,
        private readonly SyncPrimaryContactAction $contact,
        private readonly ManageAddressesAction $addresses,
        private readonly ManageHouseholdMembersAction $householdMembers,
        private readonly ManageAffiliationsAction $affiliations,
        private readonly KeepLegacyIdAction $legacyId,
    ) {}

    /**
     * @throws InvariantViolationException
     */
    public function handle(ImportRun $run, ImportRunRow $row): ImportRowOutcome
    {
        return DB::transaction(function () use ($run, $row): ImportRowOutcome {
            $values = $row->parsed ?? [];
            $source = $run->reference_source;
            $match = $this->matcher->constituent($values, $source);

            // A record that carries another ID from the row's source is someone else, however alike the two are.
            if ($match === null || $match->hasAnotherId) {
                return $this->create($run, $values, $match);
            }

            $existing = $match->constituent;

            if ($run->duplicate_policy === DuplicatePolicy::UpdateBlanks) {
                return $this->fillBlanks($existing, $values, $source);
            }

            if ($run->duplicate_policy === DuplicatePolicy::Skip) {
                $this->legacyId->handle($existing, $source, $values['legacy_id']);

                return ImportRowOutcome::skipped("Already on file as {$existing->display_name}.", $existing);
            }

            return $match->isCertain
                ? ImportRowOutcome::skipped("Legacy ID \"{$values['legacy_id']}\" is already on file as {$existing->display_name}.", $existing)
                : $this->create($run, $values);
        });
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  ConstituentMatch|null  $lookAlike  The record on file the row resembles and is numbered apart from, which the row's message names.
     *
     * @throws InvariantViolationException
     */
    private function create(ImportRun $run, array $values, ?ConstituentMatch $lookAlike = null): ImportRowOutcome
    {
        $source = $run->reference_source;
        $isIndividual = $values['type'] === ConstituentType::Individual->value;
        $householdKey = $isIndividual && is_string($values['household_key'] ?? null) ? $values['household_key'] : null;
        $household = $householdKey === null ? null : $this->matcher->household($householdKey, $source);
        $stated = $this->statedRole($values);
        $primary = $household?->members()->where('household_role', HouseholdRole::Primary)->first();
        $primaryRow = $primary === null ? null : $this->rowThatCreated($run, $primary);
        $primaryStated = $this->statedRole($primaryRow->parsed ?? []);
        $takesOver = $primaryRow !== null && $this->claim($stated) < $this->claim($primaryStated);

        $constituent = $this->create->handle($isIndividual
            ? ConstituentData::individual(
                firstName: $values['first_name'],
                lastName: $values['last_name'],
                household: $household,
                householdRole: match (true) {
                    // The first person of a household is its primary member.
                    $primary === null => null,
                    // The two change places below, which leaves the other in this role.
                    $takesOver => $primaryStated ?? HouseholdRole::Other,
                    $stated === HouseholdRole::Primary => HouseholdRole::Other,
                    default => $stated,
                },
                prefix: $values['prefix'],
                middleName: $values['middle_name'],
                suffix: $values['suffix'],
                isDeceased: (bool) $values['deceased'],
                doNotEmail: (bool) $values['do_not_email'],
                doNotMail: (bool) $values['do_not_mail'],
                doNotCall: (bool) $values['do_not_call'],
            )
            : ConstituentData::organization(
                name: (string) $values['organization_name'],
                doNotEmail: (bool) $values['do_not_email'],
                doNotMail: (bool) $values['do_not_mail'],
                doNotCall: (bool) $values['do_not_call'],
            ));

        if ($takesOver) {
            $this->householdMembers->changeRole($constituent, HouseholdRole::Primary);
        }

        if ($householdKey !== null && $household === null && $constituent->household !== null) {
            $this->legacyId->handle($constituent->household, $source, $householdKey);
        }

        if ($values['email'] !== null || $values['phone'] !== null) {
            $this->contact->handle($constituent, $values['email'], $values['phone']);
        }

        if (is_array($values['address'])) {
            $this->keepAddress($constituent, $values['address']);
        }

        $this->legacyId->handle($constituent, $source, $values['legacy_id']);

        $organization = $this->matcher->affiliatedOrganization($values, $source);

        if ($organization instanceof Constituent) {
            $this->affiliate($constituent, $organization, $values);
        }

        return ImportRowOutcome::created(
            "Imported as {$constituent->display_name}."
                .(is_string($organization) ? " {$organization} Nothing is kept of their role there." : '')
                .($lookAlike === null ? '' : " Looks like {$lookAlike->constituent->display_name}, who has the same {$lookAlike->by} and another legacy ID. Compare the two, and merge them if they are one."),
            $constituent,
        );
    }

    /**
     * @param  array<string, mixed>  $values
     *
     * @throws InvariantViolationException
     */
    private function affiliate(Constituent $person, Constituent $organization, array $values): void
    {
        $this->affiliations->add($person, $organization, new AffiliationData(
            role: AffiliationRole::tryFrom((string) ($values['affiliation_role'] ?? '')) ?? AffiliationRole::Contact,
            title: $values['affiliation_title'] ?? null,
        ));
    }

    /**
     * The row of this run that created a household's primary member. They
     * are that because their row came first, and give way to someone with a
     * better claim. A person who was on file before the run keeps their
     * place.
     */
    private function rowThatCreated(ImportRun $run, Constituent $primary): ?ImportRunRow
    {
        return ImportRunRow::query()
            ->where('constituent_id', $primary->id)
            ->where('import_run_id', $run->id)
            ->where('status', ImportRowStatus::Created)
            ->first();
    }

    /**
     * How good a claim a row's role is to being the primary member, the
     * best first. A row that gives none comes before one that says its
     * person is someone else in the household.
     */
    private function claim(?HouseholdRole $stated): int
    {
        return match ($stated) {
            HouseholdRole::Primary => 0,
            null => 1,
            HouseholdRole::Spouse => 2,
            HouseholdRole::Other => 3,
            HouseholdRole::Child => 4,
        };
    }

    /**
     * The role a row gives its person. A row read before roles were asked
     * for gives none.
     *
     * @param  array<string, mixed>  $values
     */
    private function statedRole(array $values): ?HouseholdRole
    {
        return is_string($values['household_role'] ?? null) ? HouseholdRole::tryFrom($values['household_role']) : null;
    }

    /**
     * Give a new constituent their address. A person's address is their
     * household's. Someone who joins a household that lives elsewhere keeps
     * the address as their own.
     *
     * @param  array<string, mixed>  $address
     *
     * @throws InvariantViolationException
     */
    private function keepAddress(Constituent $constituent, array $address): void
    {
        $household = $constituent->household;
        $data = $this->addressData($address);

        if ($household === null || $household->addresses()->doesntExist()) {
            $this->addresses->add($household ?? $constituent, $data, makePrimary: true);

            return;
        }

        $isSame = $household->addresses()->get()->contains(fn (Address $onFile): bool => $this->parser->key($onFile->line1) === $this->parser->key($data->line1 ?? '')
            && $this->parser->key((string) $onFile->postal_code) === $this->parser->key((string) $data->postalCode));

        if (! $isSame) {
            $this->addresses->add($constituent, $data, makePrimary: true);
        }
    }

    /**
     * Add what the row has and the record lacks: a name part, an email, a
     * phone, an address, a legacy ID, whether someone an earlier import left
     * as another member of the household is the spouse or a child, and the
     * organization they belong to. An opt-out in the row is added too. One
     * on file is never taken away.
     *
     * @param  array<string, mixed>  $values
     *
     * @throws InvariantViolationException
     */
    private function fillBlanks(Constituent $existing, array $values, string $source): ImportRowOutcome
    {
        $filled = [];

        if ($existing->type->value === $values['type']) {
            $filled = $this->fillProfile($existing, $values);
        }

        if (is_string($values['email']) && $existing->emailAddresses()->doesntExist()) {
            $this->contact->handle($existing, email: $values['email']);
            $filled[] = 'email';
        }

        if (is_string($values['phone']) && $existing->phoneNumbers()->doesntExist()) {
            $this->contact->handle($existing, phone: $values['phone']);
            $filled[] = 'phone';
        }

        if (is_array($values['address']) && ! $this->hasAddress($existing)) {
            $this->addresses->add($existing->household ?? $existing, $this->addressData($values['address']), makePrimary: true);
            $filled[] = 'address';
        }

        if ($this->fillHouseholdRole($existing, $values, $source)) {
            $filled[] = 'role in the household';
        }

        if ($this->fillAffiliation($existing, $values, $source)) {
            $filled[] = 'role at their organization';
        }

        if ($this->legacyId->handle($existing, $source, $values['legacy_id'])) {
            $filled[] = 'legacy ID';
        }

        return $filled === []
            ? ImportRowOutcome::skipped("Already on file as {$existing->display_name}, with nothing blank to fill in.", $existing)
            : ImportRowOutcome::updated("Added to {$existing->display_name}: ".implode(', ', $filled).'.', $existing);
    }

    /**
     * @param  array<string, mixed>  $values
     * @return list<string> What was filled in.
     *
     * @throws InvariantViolationException
     */
    private function fillProfile(Constituent $existing, array $values): array
    {
        $filled = [];
        $take = function (string $attribute, string $label) use ($existing, $values, &$filled): ?string {
            $onFile = $existing->getAttribute($attribute);

            if (blank($onFile) && is_string($values[$attribute] ?? null)) {
                $filled[] = $label;

                return $values[$attribute];
            }

            return is_string($onFile) ? $onFile : null;
        };
        $flag = function (string $attribute, string $key, string $label) use ($existing, $values, &$filled): bool {
            $onFile = (bool) $existing->getAttribute($attribute);

            if (! $onFile && (bool) ($values[$key] ?? false)) {
                $filled[] = $label;

                return true;
            }

            return $onFile;
        };

        $flags = [
            'doNotEmail' => $flag('do_not_email', 'do_not_email', 'do not email'),
            'doNotMail' => $flag('do_not_mail', 'do_not_mail', 'do not mail'),
            'doNotCall' => $flag('do_not_call', 'do_not_call', 'do not call'),
            'emailReceiptsOnly' => $existing->email_receipts_only,
            'anonymousDonor' => $existing->anonymous_donor,
        ];

        $data = $existing->type === ConstituentType::Individual
            ? ConstituentData::individual(...[
                'firstName' => $take('first_name', 'first name'),
                'lastName' => $take('last_name', 'last name'),
                'prefix' => $take('prefix', 'prefix'),
                'middleName' => $take('middle_name', 'middle name'),
                'suffix' => $take('suffix', 'suffix'),
                'preferredName' => $existing->preferred_name,
                'isDeceased' => $flag('is_deceased', 'deceased', 'deceased'),
                ...$flags,
            ])
            : ConstituentData::organization(...['name' => (string) $existing->organization_name, ...$flags]);

        if ($filled !== []) {
            $this->update->handle($existing, $data);
        }

        return $filled;
    }

    /**
     * Say how someone belongs to the household the row names, when they
     * are in it already and nothing on file says.
     *
     * @param  array<string, mixed>  $values
     *
     * @throws InvariantViolationException
     */
    private function fillHouseholdRole(Constituent $existing, array $values, string $source): bool
    {
        $stated = $this->statedRole($values);

        if ($existing->household_role !== HouseholdRole::Other
            || ! in_array($stated, [HouseholdRole::Spouse, HouseholdRole::Child], true)
            || ! is_string($values['household_key'] ?? null)
            || $this->matcher->household($values['household_key'], $source)?->id !== $existing->household_id) {
            return false;
        }

        $this->householdMembers->changeRole($existing, $stated);

        return true;
    }

    /**
     * Give someone their role at the organization the row names, when they
     * have never had one there.
     *
     * @param  array<string, mixed>  $values
     *
     * @throws InvariantViolationException
     */
    private function fillAffiliation(Constituent $existing, array $values, string $source): bool
    {
        $organization = $existing->isIndividual() ? $this->matcher->affiliatedOrganization($values, $source) : null;

        if (! $organization instanceof Constituent || $existing->affiliations()->where('organization_id', $organization->id)->exists()) {
            return false;
        }

        $this->affiliate($existing, $organization, $values);

        return true;
    }

    private function hasAddress(Constituent $constituent): bool
    {
        return Address::query()
            ->where(fn (Builder $query) => $query
                ->where('constituent_id', $constituent->id)
                ->when($constituent->household_id !== null, fn (Builder $query) => $query->orWhere('household_id', $constituent->household_id)))
            ->exists();
    }

    /**
     * @param  array<string, mixed>  $address
     */
    private function addressData(array $address): AddressData
    {
        return new AddressData(
            line1: $address['line1'] ?? null,
            line2: $address['line2'] ?? null,
            city: $address['city'] ?? null,
            region: $address['region'] ?? null,
            postalCode: $address['postal_code'] ?? null,
            country: (string) ($address['country'] ?? 'US'),
        );
    }
}
