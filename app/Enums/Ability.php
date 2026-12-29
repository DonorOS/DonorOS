<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * What a user may be allowed to do. A role is a set of these, and every
 * check in the workspace asks for one by name.
 *
 * Each is registered as a gate under its value, so `$user->can()`, a policy,
 * and a Filament action's `authorize()` all reach the same answer.
 */
enum Ability: string
{
    /** See people, households, and their giving. */
    case ViewConstituents = 'view-constituents';

    /** Add, edit, merge, and archive people, and keep their addresses, households, and outreach. */
    case ManageConstituents = 'manage-constituents';

    /** See and work with gifts, batches, and receipts, and add the donor of a gift that is being entered. */
    case ManageGifts = 'manage-gifts';

    /** See campaigns and funds, and what each has raised. */
    case ViewCampaignsAndFunds = 'view-campaigns-and-funds';

    /** Add, edit, and archive campaigns, funds, and giving pages. */
    case ManageCampaignsAndFunds = 'manage-campaigns-and-funds';

    /** Open the views and reports, and export them. */
    case ViewReports = 'view-reports';

    /** Change the organization's settings and its payment gateway. */
    case ManageSettings = 'manage-settings';

    /** Invite people, change their roles, and deactivate them. */
    case ManageTeam = 'manage-team';

    /** Import constituents and gifts from a file. */
    case ManageImports = 'manage-imports';

    /** See which extensions are installed, and configure them. */
    case ManageExtensions = 'manage-extensions';
}
