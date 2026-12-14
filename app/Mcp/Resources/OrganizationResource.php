<?php

declare(strict_types=1);

namespace App\Mcp\Resources;

use App\Enums\McpTier;
use App\Services\Giving\RevenueService;
use App\Services\Mcp\McpAccess;
use App\Services\Organization\OrganizationSettingsService;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Attributes\Uri;

#[Name('organization')]
#[Title('Organization')]
#[Uri('donoros://organization')]
#[Description('The organization this DonorOS serves: its name, fiscal year, currency, annual goal, revenue so far this fiscal year, and exactly what this connection may read and draft.')]
final class OrganizationResource extends DonorOsResource
{
    protected function answer(Request $request): Response
    {
        $organization = app(OrganizationSettingsService::class);
        $settings = $organization->current();
        $fiscalYear = $organization->fiscalYear();
        $currency = $settings->currency;
        $raised = app(RevenueService::class)->total($organization->fiscalYearToDate());
        $access = app(McpAccess::class);
        $user = $access->user();

        return Response::json([
            'name' => $settings->name,
            'currency' => $currency,
            'fiscal_year' => [
                'label' => $organization->fiscalYearLabel(),
                'starts_on' => $fiscalYear->from,
                'ends_on' => $fiscalYear->to,
            ],
            ...$settings->annual_goal_cents === null
                ? ['annual_goal_cents' => null, 'annual_goal_formatted' => null]
                : $this->money('annual_goal', $settings->annual_goal_cents, $currency),
            'raised_this_fiscal_year' => $this->totals($raised),
            'workspace_url' => $this->link('/'),
            'you' => $user === null ? null : [
                'name' => $user->name,
                'role' => $user->role->getLabel(),
            ],
            'this_connection' => [
                'may_read' => $access->permits(McpTier::Read),
                'may_draft' => $user !== null && $access->permits(McpTier::Draft) && $access->canDraft($user),
                'read_only_for_everyone' => $settings->mcp_read_only,
            ],
        ]);
    }
}
