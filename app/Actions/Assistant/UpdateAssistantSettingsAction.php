<?php

declare(strict_types=1);

namespace App\Actions\Assistant;

use App\Exceptions\InvariantViolationException;
use App\Models\OrganizationSetting;
use App\Services\Assistant\AssistantDrivers;
use App\Services\Demo\DemoMode;
use App\Services\Organization\OrganizationSettingsService;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Turns the assistant on or off for the whole organization, and sets the
 * most it may spend in a month. It is off until an admin turns it on,
 * because what it looks up goes to an AI provider they chose.
 */
final class UpdateAssistantSettingsAction
{
    public function __construct(
        private readonly OrganizationSettingsService $settings,
        private readonly AssistantDrivers $drivers,
        private readonly DemoMode $demo,
    ) {}

    /**
     * @param  int|null  $monthlyLimitCents  In cents of a US dollar, or null for no limit.
     *
     * @throws InvariantViolationException
     */
    public function handle(bool $enabled, ?int $monthlyLimitCents): OrganizationSetting
    {
        if ($this->demo->isEnabled()) {
            throw new InvariantViolationException('On the public demo, the assistant stays on, and no AI provider is asked.');
        }

        if ($monthlyLimitCents !== null && $monthlyLimitCents < 1) {
            throw new InvariantViolationException('Set a limit of at least one cent, or none.');
        }

        if ($enabled) {
            $this->mustBeReady($monthlyLimitCents);
        }

        $settings = DB::transaction(function () use ($enabled, $monthlyLimitCents): OrganizationSetting {
            $settings = OrganizationSetting::query()->lockForUpdate()->find(OrganizationSetting::SINGLETON_ID)
                ?? throw new InvariantViolationException('Finish setting up DonorOS before you turn the assistant on.');

            $settings->forceFill([
                'assistant_enabled' => $enabled,
                'assistant_monthly_limit_cents' => $monthlyLimitCents,
            ])->save();

            return $settings;
        });

        $this->settings->forget();

        return $settings;
    }

    /**
     * It can always be turned off, whatever the server's settings say.
     */
    private function mustBeReady(?int $monthlyLimitCents): void
    {
        try {
            $driver = $this->drivers->current();
        } catch (InvalidArgumentException $exception) {
            throw new InvariantViolationException($exception->getMessage(), previous: $exception);
        }

        if (! $driver->isConnected()) {
            throw new InvariantViolationException("Connect {$driver->label()} on the server before you turn the assistant on.");
        }

        if ($monthlyLimitCents !== null && $driver->price() === null) {
            throw new InvariantViolationException('DonorOS does not know what this model costs, so it cannot keep a limit. Set DONOROS_ASSISTANT_INPUT_PRICE and DONOROS_ASSISTANT_OUTPUT_PRICE on the server first.');
        }
    }
}
