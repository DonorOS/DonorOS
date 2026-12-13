<?php

declare(strict_types=1);

namespace DonorOS\Webhooks\Actions;

use DonorOS\Webhooks\Models\WebhookDelivery;
use Illuminate\Contracts\Config\Repository;

/**
 * Drops the deliveries that are older than the log keeps.
 *
 * The scheduler runs this every day. Recording a delivery runs it as well,
 * at most once a day, for an installation that has no scheduler.
 */
final class PruneDeliveriesAction
{
    public function __construct(
        private readonly Repository $config,
    ) {}

    /**
     * @return int How many deliveries were dropped.
     */
    public function handle(): int
    {
        $days = max(1, (int) $this->config->get('donoros-webhooks.retention_days', 30));

        return (int) WebhookDelivery::query()->where('created_at', '<', now()->subDays($days))->delete();
    }
}
