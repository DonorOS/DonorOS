<?php

declare(strict_types=1);

namespace App\Enums;

use Filament\Support\Icons\Heroicon;

/**
 * The accounts of the demo nonprofit, one for each role, by the address
 * each signs in with.
 *
 * `DemoNonprofitSeeder` creates them. In demo mode a visitor signs in as
 * one of them from the sign-in page, and none of them can be changed.
 */
enum DemoAccount: string
{
    case Admin = 'admin@example.org';
    case Development = 'development@example.org';
    case Finance = 'finance@example.org';
    case Viewer = 'viewer@example.org';

    public function email(): string
    {
        return $this->value;
    }

    /**
     * The name on the account.
     */
    public function displayName(): string
    {
        return match ($this) {
            self::Admin => 'Demo Admin',
            self::Development => 'Demo Development',
            self::Finance => 'Demo Finance',
            self::Viewer => 'Demo Viewer',
        };
    }

    public function role(): UserRole
    {
        return match ($this) {
            self::Admin => UserRole::Admin,
            self::Development => UserRole::Development,
            self::Finance => UserRole::Finance,
            self::Viewer => UserRole::Viewer,
        };
    }

    /**
     * Who would hold the account at a nonprofit.
     */
    public function label(): string
    {
        return match ($this) {
            self::Admin => 'Admin',
            self::Development => 'Development staff',
            self::Finance => 'Finance or bookkeeper',
            self::Viewer => 'Viewer',
        };
    }

    /**
     * What stands for the account on the sign-in page.
     */
    public function icon(): Heroicon
    {
        return match ($this) {
            self::Admin => Heroicon::OutlinedKey,
            self::Development => Heroicon::OutlinedHeart,
            self::Finance => Heroicon::OutlinedCalculator,
            self::Viewer => Heroicon::OutlinedEye,
        };
    }

    /**
     * What the account can see and do, and what it cannot.
     */
    public function description(): string
    {
        return match ($this) {
            self::Admin => 'Sees and changes everything, including settings, the team, imports, and extensions.',
            self::Development => 'Keeps people and households, gifts, receipts, campaigns, and funds. Does not see settings.',
            self::Finance => 'Keys a batch of checks, posts it, and issues receipts. Reads people, campaigns, and funds without changing them.',
            self::Viewer => 'Reads Home, campaigns, funds, and reports, and changes nothing. Made for a board member.',
        };
    }
}
