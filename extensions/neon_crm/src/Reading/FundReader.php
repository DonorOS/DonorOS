<?php

declare(strict_types=1);

namespace DonorOS\NeonCrm\Reading;

use App\Contracts\Imports\Data\SourcePage;
use DonorOS\NeonCrm\Api\NeonCrmApi;
use DonorOS\NeonCrm\Mapping\FundRows;

/**
 * Reads the funds, which Neon CRM gives as one list.
 */
final readonly class FundReader
{
    public function __construct(private NeonCrmApi $api, private FundRows $rows) {}

    public function page(): SourcePage
    {
        $funds = $this->api->get('/properties/funds')->records();
        $gathered = new Gathered;

        foreach ($funds as $fund) {
            $gathered->add($this->rows->map($fund));
        }

        return $gathered->page(next: null, total: count($funds));
    }
}
