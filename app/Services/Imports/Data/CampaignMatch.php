<?php

declare(strict_types=1);

namespace App\Services\Imports\Data;

use App\Models\Campaign;

/**
 * A campaign on file that a row describes.
 */
final readonly class CampaignMatch
{
    /**
     * @param  string  $by  What the two have in common, such as "code".
     * @param  bool  $isCertain  Matched by legacy ID, which names one campaign and no other.
     */
    public function __construct(
        public Campaign $campaign,
        public string $by,
        public bool $isCertain = false,
    ) {}
}
