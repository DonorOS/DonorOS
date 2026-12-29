<?php

declare(strict_types=1);

namespace App\Actions\Organization;

use App\Exceptions\InvariantViolationException;
use App\Models\OrganizationSetting;
use App\Services\Demo\DemoMode;
use App\Services\Organization\OrganizationSettingsService;
use Illuminate\Support\Facades\DB;

/**
 * Sets whether the organization asks everyone to use two-step sign-in.
 *
 * Asking it signs nobody out. A person who has not set it up is taken to
 * Sign-in security when they next open a page, and goes on once they have.
 */
final class RequireTwoStepSignInAction
{
    public function __construct(
        private readonly OrganizationSettingsService $settings,
        private readonly DemoMode $demo,
    ) {}

    /**
     * @throws InvariantViolationException
     */
    public function handle(bool $required): OrganizationSetting
    {
        if ($this->demo->isEnabled()) {
            throw new InvariantViolationException('The public demo has no two-step sign-in: its accounts are shared.');
        }

        $settings = DB::transaction(function () use ($required): OrganizationSetting {
            $settings = OrganizationSetting::query()->lockForUpdate()->find(OrganizationSetting::SINGLETON_ID)
                ?? throw new InvariantViolationException('Finish setting up DonorOS before changing how people sign in.');

            $settings->forceFill(['requires_two_step_sign_in' => $required])->save();

            return $settings;
        });

        $this->settings->forget();

        return $settings;
    }
}
