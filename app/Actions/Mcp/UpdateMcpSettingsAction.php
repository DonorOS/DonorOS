<?php

declare(strict_types=1);

namespace App\Actions\Mcp;

use App\Exceptions\InvariantViolationException;
use App\Models\OrganizationSetting;
use App\Services\Demo\DemoMode;
use App\Services\Organization\OrganizationSettingsService;
use Illuminate\Support\Facades\DB;

/**
 * Sets the organization's two switches for AI connections (RFC 003): whether
 * they reach DonorOS at all, and whether they may only read. Turning them off
 * or limiting them takes effect from each connection's next request; no
 * token needs to be revoked.
 */
final class UpdateMcpSettingsAction
{
    public function __construct(
        private readonly OrganizationSettingsService $settings,
        private readonly DemoMode $demo,
    ) {}

    /**
     * @throws InvariantViolationException
     */
    public function handle(bool $enabled, bool $readOnly): OrganizationSetting
    {
        if ($this->demo->isEnabled()) {
            throw new InvariantViolationException('On the public demo, AI connections stay on and read-only.');
        }

        $settings = DB::transaction(function () use ($enabled, $readOnly): OrganizationSetting {
            $settings = OrganizationSetting::query()->lockForUpdate()->find(OrganizationSetting::SINGLETON_ID)
                ?? throw new InvariantViolationException('Finish setting up DonorOS before changing AI connections.');

            $settings->forceFill(['mcp_enabled' => $enabled, 'mcp_read_only' => $readOnly])->save();

            return $settings;
        });

        $this->settings->forget();

        return $settings;
    }
}
