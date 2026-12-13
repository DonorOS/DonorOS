<?php

declare(strict_types=1);

namespace App\Enums;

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
     * What a visitor can try with the account, in a line.
     */
    public function description(): string
    {
        return match ($this) {
            self::Admin => 'Everything: settings, team, imports, extensions, and all the work below.',
            self::Development => 'People and households, gifts, receipts, campaigns, funds, and reports.',
            self::Finance => 'Key a batch of checks, post it, and issue receipts.',
            self::Viewer => 'Read-only: the Home page, campaigns, funds, and reports.',
        };
    }
}
