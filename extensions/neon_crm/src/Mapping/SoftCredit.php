<?php

declare(strict_types=1);

namespace DonorOS\NeonCrm\Mapping;

/**
 * Whom Neon CRM recognizes for a donation beside its donor, and for how much.
 */
final readonly class SoftCredit
{
    /**
     * @param  string  $recipient  The ID of the account it recognizes.
     * @param  string  $amount  As Neon CRM gave it.
     */
    public function __construct(
        public string $recipient,
        public string $amount,
    ) {}
}
