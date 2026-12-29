<?php

declare(strict_types=1);

namespace App\Services\DataHealth;

use App\Models\Constituent;
use App\Services\Constituents\MatchKeyService;
use App\Services\DataHealth\Checks\CannotBeReceiptedCheck;
use App\Services\DataHealth\Checks\DeceasedWithOpenItemsCheck;
use App\Services\DataHealth\Checks\DormantCheck;
use App\Services\DataHealth\Checks\HouseholdRoleNotSetCheck;
use App\Services\DataHealth\Checks\IncompleteNameCheck;
use App\Services\DataHealth\Checks\LikelyDuplicatesCheck;
use App\Services\DataHealth\Checks\NoWayToReachCheck;
use App\Services\DataHealth\Data\DataHealthFinding;
use App\Services\Giving\Data\Period;
use App\Services\Organization\OrganizationSettingsService;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Builder;

/**
 * The checks of the records on file, and what each finds.
 */
final class DataHealthService
{
    /**
     * The checks, the most pressing first.
     *
     * @var list<class-string<DataHealthCheck>>
     */
    public const array CHECKS = [
        LikelyDuplicatesCheck::class,
        CannotBeReceiptedCheck::class,
        DeceasedWithOpenItemsCheck::class,
        NoWayToReachCheck::class,
        HouseholdRoleNotSetCheck::class,
        IncompleteNameCheck::class,
        DormantCheck::class,
    ];

    public function __construct(
        private readonly Container $container,
        private readonly MatchKeyService $matchKeys,
        private readonly OrganizationSettingsService $organization,
    ) {}

    /**
     * @return list<DataHealthCheck>
     */
    public function checks(): array
    {
        return array_map(fn (string $check): DataHealthCheck => $this->container->make($check), self::CHECKS);
    }

    /**
     * @return list<string>
     */
    public function keys(): array
    {
        return array_map(fn (DataHealthCheck $check): string => $check->key(), $this->checks());
    }

    public function find(string $key): ?DataHealthCheck
    {
        return array_find($this->checks(), fn (DataHealthCheck $check): bool => $check->key() === $key);
    }

    /**
     * What every check found, in the order of the checks.
     *
     * @return list<DataHealthFinding>
     */
    public function summary(): array
    {
        return array_map(fn (DataHealthCheck $check): DataHealthFinding => new DataHealthFinding(
            key: $check->key(),
            label: $check->label(),
            description: $check->description(),
            count: $check->count(),
        ), $this->checks());
    }

    /**
     * Whether the records on file are still being compared, so the count
     * of duplicates may yet rise.
     */
    public function isChecking(): bool
    {
        return ! $this->matchKeys->isBuilt();
    }

    /**
     * The constituents a check lists, with what a list of them shows: how
     * each is reached, their lifetime giving as `lifetime_cents`, and
     * their last gift as `last_gift_on`.
     *
     * @return Builder<Constituent>
     */
    public function records(DataHealthCheck $check): Builder
    {
        return $check->query()
            ->withGiving('lifetime_cents', Period::allTime(), $this->organization->currency())
            ->withLastGiftOn()
            ->with(['primaryEmail', 'primaryPhone']);
    }
}
