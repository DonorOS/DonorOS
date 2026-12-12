<?php

declare(strict_types=1);

namespace App\Actions\Organization;

use App\Models\OrganizationSetting;
use App\Services\Organization\OrganizationSettingsService;
use Illuminate\Support\Facades\DB;

/**
 * Puts the Getting Started list away for good. It is shown to the
 * organization, not to one person, so one dismissal hides it for everyone.
 */
final class DismissGettingStartedAction
{
    public function __construct(
        private readonly OrganizationSettingsService $settings,
    ) {}

    public function handle(): void
    {
        DB::transaction(function (): void {
            $settings = OrganizationSetting::query()->lockForUpdate()->find(OrganizationSetting::SINGLETON_ID);

            if ($settings !== null && $settings->getting_started_dismissed_at === null) {
                $settings->forceFill(['getting_started_dismissed_at' => now()])->save();
            }
        });

        $this->settings->forget();
    }
}
