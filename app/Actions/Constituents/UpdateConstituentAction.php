<?php

declare(strict_types=1);

namespace App\Actions\Constituents;

use App\Actions\Constituents\Data\ConstituentData;
use App\Enums\ConstituentType;
use App\Events\ConstituentUpdated;
use App\Exceptions\InvariantViolationException;
use App\Models\Constituent;
use App\Services\Constituents\ConstituentNameService;
use App\Services\Constituents\MatchKeyService;
use App\Services\Events\DomainEventDispatcher;
use App\Services\Households\HouseholdNamingService;
use Illuminate\Support\Facades\DB;

/**
 * Changes a constituent's name and preferences.
 *
 * The names shown in lists and the household's salutations are generated,
 * so they are generated again here. Household membership is not changed:
 * that is `ManageHouseholdMembersAction`.
 */
final class UpdateConstituentAction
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
    public function handle(Constituent $constituent, ConstituentData $data): Constituent
    {
        return DB::transaction(function () use ($constituent, $data): Constituent {
            $constituent = Constituent::query()->whereKey($constituent->getKey())->lockForUpdate()->firstOrFail();

            if ($constituent->type !== $data->type) {
                throw new InvariantViolationException('An individual cannot become an organization, or an organization an individual.');
            }

            $constituent->fill([
                'do_not_email' => $data->doNotEmail,
                'do_not_mail' => $data->doNotMail,
                'do_not_call' => $data->doNotCall,
                'email_receipts_only' => $data->emailReceiptsOnly,
                'anonymous_donor' => $data->anonymousDonor,
            ]);

            if ($data->customFields !== []) {
                $constituent->custom_fields = $data->customFields;
            }

            $constituent = match ($data->type) {
                ConstituentType::Individual => $this->updateIndividual($constituent, $data),
                ConstituentType::Organization => $this->updateOrganization($constituent, $data),
            };

            $this->matchKeys->refresh($constituent);

            $this->events->raise(ConstituentUpdated::from($constituent));

            return $constituent;
        });
    }

    private function updateIndividual(Constituent $individual, ConstituentData $data): Constituent
    {
        if (blank($data->firstName) && blank($data->lastName)) {
            throw new InvariantViolationException('An individual needs a first name or a last name.');
        }

        $individual->fill([
            'prefix' => $data->prefix,
            'first_name' => $data->firstName,
            'middle_name' => $data->middleName,
            'last_name' => $data->lastName,
            'suffix' => $data->suffix,
            'preferred_name' => $data->preferredName,
            'display_name' => $this->names->displayName($data->firstName, $data->lastName, $data->suffix),
            'sort_name' => $this->names->sortName($data->firstName, $data->lastName),
            'is_deceased' => $data->isDeceased,
        ])->save();

        if ($individual->household !== null) {
            $this->householdNaming->refresh($individual->household);
        }

        return $individual;
    }

    private function updateOrganization(Constituent $organization, ConstituentData $data): Constituent
    {
        if (blank($data->organizationName)) {
            throw new InvariantViolationException('An organization needs a name.');
        }

        $organization->fill([
            'organization_name' => $data->organizationName,
            'display_name' => $data->organizationName,
            'sort_name' => $data->organizationName,
        ])->save();

        return $organization;
    }
}
