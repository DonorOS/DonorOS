<?php

declare(strict_types=1);

namespace App\Services\Setup;

use App\Contracts\Payments\PaymentGateway;
use App\Enums\GatewayMode;
use App\Enums\GiftBatchStatus;
use App\Enums\ImportRunStatus;
use App\Models\GiftBatch;
use App\Models\GivingPage;
use App\Models\ImportRun;
use App\Services\Organization\OrganizationSettingsService;

/**
 * The first things a new organization does in DonorOS, and which of them
 * are done. The list is for an installation that went through first-run
 * setup, until it is put away or everything on it is done.
 */
final class GettingStartedService
{
    public const string IMPORT = 'import';

    public const string BATCH = 'batch';

    public const string GIVING_PAGE = 'giving_page';

    public const string GATEWAY = 'gateway';

    public function __construct(
        private readonly OrganizationSettingsService $settings,
        private readonly PaymentGateway $gateway,
    ) {}

    /**
     * Each step, and whether it is done.
     *
     * @return array<string, bool>
     */
    public function steps(): array
    {
        return [
            self::IMPORT => ImportRun::query()->where('status', ImportRunStatus::Finished)->exists(),
            self::BATCH => GiftBatch::query()->where('status', GiftBatchStatus::Posted)->exists(),
            self::GIVING_PAGE => GivingPage::query()->open()->exists(),
            self::GATEWAY => $this->gateway->mode() !== GatewayMode::NotConfigured,
        ];
    }

    /**
     * The name of the gateway the last step connects.
     */
    public function gatewayLabel(): string
    {
        return $this->gateway->label();
    }

    /**
     * Whether the list is still to be shown.
     */
    public function isOpen(): bool
    {
        $settings = $this->settings->current();

        return $settings->setup_completed_at !== null
            && $settings->getting_started_dismissed_at === null
            && in_array(false, $this->steps(), true);
    }
}
