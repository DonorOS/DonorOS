<?php

declare(strict_types=1);

namespace App\Filament\Clusters\CampaignsAndFunds;

use App\Enums\DuotoneIcon;
use BackedEnum;
use Filament\Clusters\Cluster;
use Filament\Pages\Enums\SubNavigationPosition;

/**
 * Where money is raised and where it goes: campaigns and funds.
 */
final class CampaignsAndFundsCluster extends Cluster
{
    protected static ?string $title = 'Campaigns & Funds';

    protected static ?string $slug = 'campaigns';

    protected static string|BackedEnum|null $navigationIcon = DuotoneIcon::FlagPennant;

    protected static ?int $navigationSort = 4;

    protected static ?SubNavigationPosition $subNavigationPosition = SubNavigationPosition::Top;
}
