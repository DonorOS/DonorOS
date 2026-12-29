<?php

declare(strict_types=1);

namespace App\Services\Assistant;

use App\Models\AssistantUsage;
use App\Services\Assistant\Data\MonthlyUse;
use App\Services\Organization\OrganizationSettingsService;
use Carbon\CarbonImmutable;

/**
 * What the assistant has used this month, and whether the organization's
 * limit lets it go on (RFC 004, section 6).
 *
 * It is an estimate, worked out from the tokens each provider reports and
 * the price it lists. The provider's own bill is the one that counts.
 */
final class AssistantUsageService
{
    public function __construct(
        private readonly OrganizationSettingsService $settings,
        private readonly AssistantDrivers $drivers,
    ) {}

    public function thisMonth(): MonthlyUse
    {
        $row = AssistantUsage::query()
            ->toBase()
            ->where('created_at', '>=', CarbonImmutable::now()->startOfMonth())
            ->selectRaw('count(*) as requests')
            ->selectRaw('coalesce(sum(input_tokens + output_tokens + cache_read_tokens + cache_write_tokens), 0) as tokens')
            ->selectRaw('coalesce(sum(cost_micros), 0) as cost_micros')
            ->selectRaw('count(*) - count(cost_micros) as unpriced')
            ->first();

        return new MonthlyUse(
            requests: (int) ($row->requests ?? 0),
            tokens: (int) ($row->tokens ?? 0),
            costMicros: (int) ($row->cost_micros ?? 0),
            unpriced: (int) ($row->unpriced ?? 0),
            limitCents: $this->settings->current()->assistant_monthly_limit_cents,
        );
    }

    /**
     * Why the organization's limit stops the assistant now, or null when it
     * does not. A limit cannot be kept without a price to count by, so
     * without one it stops the assistant.
     */
    public function refusal(): ?string
    {
        if ($this->settings->current()->assistant_monthly_limit_cents === null) {
            return null;
        }

        if ($this->drivers->current()->price() === null) {
            return 'The organization has set a monthly limit, and DonorOS does not know what this model costs. An admin can give its price or remove the limit.';
        }

        return $this->thisMonth()->hasReachedLimit()
            ? 'The assistant has reached this month\'s spending limit. An admin can raise it under AI Connections.'
            : null;
    }
}
