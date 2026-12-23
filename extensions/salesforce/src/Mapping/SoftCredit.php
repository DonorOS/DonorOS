<?php

declare(strict_types=1);

namespace DonorOS\Salesforce\Mapping;

/**
 * Whom a donation recognizes beside its donor.
 */
final readonly class SoftCredit
{
    /**
     * @param  string  $constituent  The ID of the contact or the organization credited.
     * @param  string  $type  The kind of credit, as an import names it. Blank when the role says nothing DonorOS keeps.
     * @param  int|null  $cents  How much of the donation is credited. Null for all of it.
     */
    public function __construct(
        public string $constituent,
        public string $type = '',
        public ?int $cents = null,
    ) {}
}
