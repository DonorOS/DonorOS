<?php

declare(strict_types=1);

namespace App\Services\Payments;

use App\Exceptions\InvariantViolationException;
use App\Models\Campaign;
use App\Models\Fund;
use App\Services\Organization\OrganizationSettingsService;
use App\Services\Payments\Data\GatewayDesignation;

/**
 * Decides the fund and campaign of a gift that arrives from a gateway.
 *
 * A payment names them in its metadata, as `fund_id` and `campaign_id`.
 * One that names no fund, or a fund that is archived or unknown, goes to
 * the organization's default fund, and the summary of the event says so.
 */
final class GatewayDesignationService
{
    public function __construct(
        private readonly OrganizationSettingsService $settings,
    ) {}

    /**
     * @throws InvariantViolationException When no fund is named and no default fund is set.
     */
    public function for(?int $fundId, ?int $campaignId): GatewayDesignation
    {
        $notes = [];
        $fund = $fundId === null ? null : Fund::query()->active()->whereKey($fundId)->first();

        if ($fund === null) {
            $fund = $this->settings->current()->defaultFund()->active()->first();

            if ($fund === null) {
                throw new InvariantViolationException(
                    'Choose a default fund in Settings. A payment that names no fund is recorded to it.',
                );
            }

            if ($fundId !== null) {
                $notes[] = "The payment named fund {$fundId}, which is archived or unknown, so the default fund was used.";
            }
        }

        $campaign = $campaignId === null ? null : Campaign::query()->active()->whereKey($campaignId)->first();

        if ($campaignId !== null && $campaign === null) {
            $notes[] = "The payment named campaign {$campaignId}, which is archived or unknown, so no campaign was set.";
        }

        return new GatewayDesignation($fund, $campaign, $notes);
    }
}
