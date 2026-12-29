<?php

declare(strict_types=1);

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasDescription;
use Filament\Support\Contracts\HasLabel;

/**
 * The four roles a user can hold. Each is a fixed set of abilities: there is
 * no matrix of permissions to keep.
 */
enum UserRole: string implements HasColor, HasDescription, HasLabel
{
    case Admin = 'admin';
    case Development = 'development';
    case Finance = 'finance';
    case Viewer = 'viewer';

    public function getLabel(): string
    {
        return match ($this) {
            self::Admin => 'Admin',
            self::Development => 'Development staff',
            self::Finance => 'Finance',
            self::Viewer => 'Viewer',
        };
    }

    public function getDescription(): string
    {
        return match ($this) {
            self::Admin => 'Everything, including settings, payments, imports, and the team.',
            self::Development => 'People, gifts, batches, receipts, campaigns, funds, and reports. No settings, imports, or team.',
            self::Finance => 'Gifts, batches, receipts, and reports. Adds a new donor while entering a batch. Otherwise people, campaigns, and funds are read-only.',
            self::Viewer => 'The Home page, campaigns, funds, and reports, read-only. For board members.',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Admin => 'primary',
            self::Development => 'success',
            self::Finance => 'info',
            self::Viewer => 'gray',
        };
    }

    /**
     * @return list<Ability>
     */
    public function abilities(): array
    {
        return match ($this) {
            self::Admin => Ability::cases(),
            self::Development => [
                Ability::ViewConstituents,
                Ability::ManageConstituents,
                Ability::ManageGifts,
                Ability::ViewCampaignsAndFunds,
                Ability::ManageCampaignsAndFunds,
                Ability::ViewReports,
            ],
            self::Finance => [
                Ability::ViewConstituents,
                Ability::ManageGifts,
                Ability::ViewCampaignsAndFunds,
                Ability::ViewReports,
            ],
            self::Viewer => [
                Ability::ViewCampaignsAndFunds,
                Ability::ViewReports,
            ],
        };
    }

    public function allows(Ability $ability): bool
    {
        return in_array($ability, $this->abilities(), true);
    }
}
