<?php

declare(strict_types=1);

namespace App\Enums;

use App\Mcp\Tools\AddGiftToDraftBatchTool;
use App\Mcp\Tools\CreateDonorTool;
use App\Mcp\Tools\DonorOsTool;
use App\Mcp\Tools\FindLapsedDonorsTool;
use App\Mcp\Tools\GetBatchDetailTool;
use App\Mcp\Tools\GetDataHealthTool;
use App\Mcp\Tools\GetDonorProfileTool;
use App\Mcp\Tools\GetGiftDetailTool;
use App\Mcp\Tools\GetGivingSummaryTool;
use App\Mcp\Tools\GetStewardshipCuesTool;
use App\Mcp\Tools\ListBatchesTool;
use App\Mcp\Tools\ListDonorNotesTool;
use App\Mcp\Tools\ListFundsAndCampaignsTool;
use App\Mcp\Tools\ListGiftsTool;
use App\Mcp\Tools\LogDonorNoteTool;
use App\Mcp\Tools\SearchDonorsTool;
use App\Mcp\Tools\StageDraftBatchTool;
use App\Mcp\Tools\UpdateDonorContactTool;
use Filament\Support\Contracts\HasLabel;

/**
 * An area of the workspace, and the few tools the assistant is given while
 * a person is in it (RFC 004, section 2).
 *
 * This is the one place that says which tools go with which screens. The
 * tools are the ones AI connections use: none is written for the assistant.
 */
enum AssistantArea: string implements HasLabel
{
    case Overview = 'overview';
    case People = 'people';
    case Gifts = 'gifts';
    case Campaigns = 'campaigns';
    case Reports = 'reports';
    case DataHealth = 'data_health';
    case Extensions = 'extensions';

    public function getLabel(): string
    {
        return match ($this) {
            self::Overview => 'Home',
            self::People => 'People & Households',
            self::Gifts => 'Gifts',
            self::Campaigns => 'Campaigns & Funds',
            self::Reports => 'Views & Reports',
            self::DataHealth => 'Data Health',
            self::Extensions => 'Extensions',
        };
    }

    /**
     * What the area's tools are for, as the assistant is told when it looks
     * for tools it does not have.
     */
    public function purpose(): string
    {
        return match ($this) {
            self::Overview => 'who to get in touch with now, giving at a glance',
            self::People => 'finding donors, their profiles and notes, adding a donor, contact details, logging a contact',
            self::Gifts => 'gifts, receipts, and batches, and preparing a draft batch',
            self::Campaigns => 'funds, campaigns, and what each raised',
            self::Reports => 'giving totals, lapsed donors, stewardship lists',
            self::DataHealth => 'records to put right, likely duplicates',
            self::Extensions => 'what the organization\'s extensions keep',
        };
    }

    /**
     * The core's tools for the area, the most useful first. A person is
     * offered those their role allows. The tools of extensions are added by
     * `AssistantToolbox`.
     *
     * @return list<class-string<DonorOsTool>>
     */
    public function tools(): array
    {
        return match ($this) {
            self::Overview => [
                GetStewardshipCuesTool::class,
                GetGivingSummaryTool::class,
                SearchDonorsTool::class,
                GetDonorProfileTool::class,
                LogDonorNoteTool::class,
            ],
            self::People => [
                SearchDonorsTool::class,
                GetDonorProfileTool::class,
                ListDonorNotesTool::class,
                ListGiftsTool::class,
                LogDonorNoteTool::class,
                UpdateDonorContactTool::class,
                CreateDonorTool::class,
            ],
            self::Gifts => [
                GetGiftDetailTool::class,
                ListGiftsTool::class,
                ListBatchesTool::class,
                GetBatchDetailTool::class,
                SearchDonorsTool::class,
                ListFundsAndCampaignsTool::class,
                StageDraftBatchTool::class,
                AddGiftToDraftBatchTool::class,
            ],
            self::Campaigns => [
                ListFundsAndCampaignsTool::class,
                GetGivingSummaryTool::class,
                ListGiftsTool::class,
            ],
            self::Reports => [
                GetGivingSummaryTool::class,
                FindLapsedDonorsTool::class,
                GetStewardshipCuesTool::class,
                ListFundsAndCampaignsTool::class,
                SearchDonorsTool::class,
                GetDonorProfileTool::class,
            ],
            self::DataHealth => [
                GetDataHealthTool::class,
                SearchDonorsTool::class,
                GetDonorProfileTool::class,
                UpdateDonorContactTool::class,
            ],
            self::Extensions => [],
        };
    }
}
