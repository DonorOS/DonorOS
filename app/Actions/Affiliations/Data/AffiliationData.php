<?php

declare(strict_types=1);

namespace App\Actions\Affiliations\Data;

use App\Enums\AffiliationRole;
use Carbon\CarbonImmutable;

/**
 * What an affiliation says: a person's role at an organization, and from
 * when to when. Without an end date it is current.
 */
final readonly class AffiliationData
{
    public function __construct(
        public AffiliationRole $role,
        public ?string $title = null,
        public ?CarbonImmutable $startedOn = null,
        public ?CarbonImmutable $endedOn = null,
        public bool $isPrimaryContact = false,
    ) {}
}
