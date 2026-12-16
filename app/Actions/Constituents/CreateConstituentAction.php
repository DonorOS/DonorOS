<?php

declare(strict_types=1);

namespace App\Actions\Constituents;

use App\Actions\Constituents\Data\ConstituentData;
use App\Enums\ConstituentType;
use App\Enums\HouseholdRole;
use App\Events\ConstituentCreated;
use App\Exceptions\InvariantViolationException;
use App\Models\Constituent;
use App\Models\Household;
use App\Services\Constituents\ConstituentNameService;
use App\Services\Constituents\MatchKeyService;
use App\Services\Events\DomainEventDispatcher;
use App\Services\Households\HouseholdNamingService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Creates a person or an organization.
 *
 * Every individual belongs to a household. One is created with the person
 * unless they join an existing household. An organization never has one.
 */
final class CreateConstituentAction
{
    public function __construct(
        private readonly ConstituentNameService $names,
        private readonly HouseholdNamingService $householdNaming,
        private readonly MatchKeyService $matchKeys,
        private readonly DomainEventDispatcher $events,
    ) {}

    /**
     * @throws InvariantViolationException
     */
    public function handle(ConstituentData $data): Constituent
    {
        return DB::transaction(function () use ($data): Constituent {
            $constituent = match ($data->type) {
                ConstituentType::Individual => $this->createIndividual($data),
                ConstituentType::Organization => $this->createOrganization($data),
            };

            $this->matchKeys->refresh($constituent);

            $this->events->raise(ConstituentCreated::from($constituent));

            return $constituent;
        });
    }

    private function createIndividual(ConstituentData $data): Constituent
    {
        if (blank($data->firstName) && blank($data->lastName)) {
            throw new InvariantViolationException('An individual needs a first name or a last name.');
        }

        $individual = new Constituent([
            ...$this->sharedAttributes($data),
            'prefix' => $data->prefix,
            'first_name' => $data->firstName,
            'middle_name' => $data->middleName,
            'last_name' => $data->lastName,
            'suffix' => $data->suffix,
            'preferred_name' => $data->preferredName,
            'display_name' => $this->names->displayName($data->firstName, $data->lastName, $data->suffix),
            'sort_name' => $this->names->sortName($data->firstName, $data->lastName),
            'is_deceased' => $data->isDeceased,
        ]);

        if ($data->household === null) {
            return $this->createWithOwnHousehold($individual, $data);
        }

        $household = Household::query()->whereKey($data->household->getKey())->lockForUpdate()->firstOrFail();
        $hasPrimary = $household->members()->where('household_role', HouseholdRole::Primary)->exists();
        $role = $data->householdRole ?? ($hasPrimary ? HouseholdRole::Other : HouseholdRole::Primary);

        if ($role === HouseholdRole::Primary && $hasPrimary) {
            throw new InvariantViolationException('The household already has a primary member.');
        }

        $individual->fill(['household_id' => $household->id, 'household_role' => $role])->save();

        $this->householdNaming->refresh($household);

        return $individual->setRelation('household', $household);
    }

    private function createWithOwnHousehold(Constituent $individual, ConstituentData $data): Constituent
    {
        if ($data->householdRole !== null && $data->householdRole !== HouseholdRole::Primary) {
            throw new InvariantViolationException('The first member of a household is its primary member.');
        }

        $individual->household_role = HouseholdRole::Primary;

        $household = Household::create($this->householdNaming->generate(new Collection([$individual])));

        $individual->fill(['household_id' => $household->id])->save();

        return $individual->setRelation('household', $household);
    }

    private function createOrganization(ConstituentData $data): Constituent
    {
        if (blank($data->organizationName)) {
            throw new InvariantViolationException('An organization needs a name.');
        }

        return Constituent::create([
            ...$this->sharedAttributes($data),
            'organization_name' => $data->organizationName,
            'display_name' => $data->organizationName,
            'sort_name' => $data->organizationName,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function sharedAttributes(ConstituentData $data): array
    {
        $attributes = [
            'type' => $data->type,
            'do_not_email' => $data->doNotEmail,
            'do_not_mail' => $data->doNotMail,
            'do_not_call' => $data->doNotCall,
            'email_receipts_only' => $data->emailReceiptsOnly,
            'anonymous_donor' => $data->anonymousDonor,
        ];

        if ($data->customFields !== []) {
            $attributes['custom_fields'] = $data->customFields;
        }

        return $attributes;
    }
}
