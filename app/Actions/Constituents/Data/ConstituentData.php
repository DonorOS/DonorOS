<?php

declare(strict_types=1);

namespace App\Actions\Constituents\Data;

use App\Enums\ConstituentType;
use App\Enums\HouseholdRole;
use App\Models\Household;

/**
 * What is needed to create a constituent. Build it with `individual()` or
 * `organization()`.
 */
final readonly class ConstituentData
{
    /**
     * @param  array<string, mixed>  $customFields
     */
    private function __construct(
        public ConstituentType $type,
        public ?string $firstName = null,
        public ?string $lastName = null,
        public ?string $organizationName = null,
        public ?Household $household = null,
        public ?HouseholdRole $householdRole = null,
        public ?string $prefix = null,
        public ?string $middleName = null,
        public ?string $suffix = null,
        public ?string $preferredName = null,
        public bool $isDeceased = false,
        public bool $doNotEmail = false,
        public bool $doNotMail = false,
        public bool $doNotCall = false,
        public bool $emailReceiptsOnly = false,
        public bool $anonymousDonor = false,
        public array $customFields = [],
    ) {}

    /**
     * A person. Without a household, one is created for them and they become
     * its primary member. With one, they join it in the given role.
     *
     * @param  array<string, mixed>  $customFields
     */
    public static function individual(
        ?string $firstName = null,
        ?string $lastName = null,
        ?Household $household = null,
        ?HouseholdRole $householdRole = null,
        ?string $prefix = null,
        ?string $middleName = null,
        ?string $suffix = null,
        ?string $preferredName = null,
        bool $isDeceased = false,
        bool $doNotEmail = false,
        bool $doNotMail = false,
        bool $doNotCall = false,
        bool $emailReceiptsOnly = false,
        bool $anonymousDonor = false,
        array $customFields = [],
    ): self {
        return new self(
            type: ConstituentType::Individual,
            firstName: $firstName,
            lastName: $lastName,
            household: $household,
            householdRole: $householdRole,
            prefix: $prefix,
            middleName: $middleName,
            suffix: $suffix,
            preferredName: $preferredName,
            isDeceased: $isDeceased,
            doNotEmail: $doNotEmail,
            doNotMail: $doNotMail,
            doNotCall: $doNotCall,
            emailReceiptsOnly: $emailReceiptsOnly,
            anonymousDonor: $anonymousDonor,
            customFields: $customFields,
        );
    }

    /**
     * A company, foundation, or other organization. It never has a household.
     *
     * @param  array<string, mixed>  $customFields
     */
    public static function organization(
        string $name,
        bool $doNotEmail = false,
        bool $doNotMail = false,
        bool $doNotCall = false,
        bool $emailReceiptsOnly = false,
        bool $anonymousDonor = false,
        array $customFields = [],
    ): self {
        return new self(
            type: ConstituentType::Organization,
            organizationName: $name,
            doNotEmail: $doNotEmail,
            doNotMail: $doNotMail,
            doNotCall: $doNotCall,
            emailReceiptsOnly: $emailReceiptsOnly,
            anonymousDonor: $anonymousDonor,
            customFields: $customFields,
        );
    }
}
