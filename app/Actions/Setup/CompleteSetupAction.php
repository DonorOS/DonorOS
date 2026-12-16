<?php

declare(strict_types=1);

namespace App\Actions\Setup;

use App\Actions\Funds\Data\FundData;
use App\Actions\Funds\ManageFundsAction;
use App\Actions\Organization\UpdateOrganizationSettingsAction;
use App\Actions\Organization\UpdateReceiptSettingsAction;
use App\Actions\Setup\Data\SetupData;
use App\Actions\Users\CreateUserAction;
use App\Enums\UserRole;
use App\Exceptions\InvariantViolationException;
use App\Models\Fund;
use App\Models\OrganizationSetting;
use App\Models\User;
use App\Services\Organization\OrganizationSettingsService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Finishes first-run setup: the first admin, the organization's profile and
 * identity, and its default fund, all at once or not at all.
 *
 * Setup happens once. It is refused as soon as anyone has an account, so
 * it cannot be used to add an admin to an installation that has one.
 */
final class CompleteSetupAction
{
    private const string ALREADY_SET_UP = 'DonorOS is already set up. Sign in to continue.';

    public function __construct(
        private readonly UpdateOrganizationSettingsAction $updateOrganization,
        private readonly UpdateReceiptSettingsAction $updateIdentity,
        private readonly CreateUserAction $createUser,
        private readonly ManageFundsAction $funds,
        private readonly OrganizationSettingsService $settings,
    ) {}

    /**
     * @throws InvariantViolationException
     */
    public function handle(SetupData $data): User
    {
        try {
            return DB::transaction(function () use ($data): User {
                // The one settings row is written first. It is locked until
                // setup commits, so two setups cannot both find no users.
                $this->updateOrganization->handle(
                    $data->organizationName,
                    $data->fiscalYearStartMonth,
                    $data->annualGoalCents,
                    $this->defaultFund($data->fundName),
                );

                if (User::query()->exists()) {
                    throw new InvariantViolationException(self::ALREADY_SET_UP);
                }

                $this->updateIdentity->handle($data->identity);

                $admin = $this->createUser->handle($data->name, $data->email, UserRole::Admin, $data->password);

                // An organization that is only now set up has no constituent whose match keys are still to build.
                OrganizationSetting::query()->findOrFail(OrganizationSetting::SINGLETON_ID)
                    ->forceFill(['setup_completed_at' => now(), 'match_keys_built_at' => now()])
                    ->save();

                return $admin;
            });
        } catch (UniqueConstraintViolationException) {
            throw new InvariantViolationException(self::ALREADY_SET_UP);
        } finally {
            $this->settings->forget();
        }
    }

    /**
     * The fund of that name, created if there is none. It is offered on
     * giving pages, so the first page has a fund to give to.
     *
     * @throws InvariantViolationException
     */
    private function defaultFund(string $name): Fund
    {
        $name = trim((string) preg_replace('/\s+/', ' ', $name));

        if ($name === '') {
            throw new InvariantViolationException('The default fund needs a name.');
        }

        if (mb_strlen($name) > ManageFundsAction::NAME_LIMIT) {
            throw new InvariantViolationException('The name of the default fund can be at most '.ManageFundsAction::NAME_LIMIT.' characters.');
        }

        $fund = Fund::query()->whereRaw('lower(name) = ?', [mb_strtolower($name)])->first();

        if ($fund === null) {
            return $this->funds->create(new FundData(name: $name, isPublic: true));
        }

        if (! $fund->isArchived() && ! $fund->is_public) {
            return $this->funds->update($fund, FundData::from($fund, isPublic: true));
        }

        return $fund;
    }
}
