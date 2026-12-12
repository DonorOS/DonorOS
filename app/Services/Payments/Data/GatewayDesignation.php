<?php

declare(strict_types=1);

namespace App\Services\Payments\Data;

use App\Models\Campaign;
use App\Models\Fund;

/**
 * Where a gateway gift goes, and anything a person should know about how
 * that was decided.
 */
final readonly class GatewayDesignation
{
    /**
     * @param  list<string>  $notes
     */
    public function __construct(
        public Fund $fund,
        public ?Campaign $campaign = null,
        public array $notes = [],
    ) {}
}
