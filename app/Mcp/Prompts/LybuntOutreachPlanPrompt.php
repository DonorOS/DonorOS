<?php

declare(strict_types=1);

namespace App\Mcp\Prompts;

use App\Enums\Ability;
use App\Enums\McpTier;
use App\Services\Mcp\LapsedDonorService;
use App\Services\Money\MoneyService;
use App\Services\Organization\OrganizationSettingsService;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Prompts\Argument;

#[Name('lybunt-outreach-plan')]
#[Title('LYBUNT outreach plan')]
#[Description('A plan to win back donors who gave last fiscal year but not yet this one: who they are, grouped by what they gave, with a way to reach each group and a draft message for each.')]
final class LybuntOutreachPlanPrompt extends DonorOsPrompt
{
    public function tier(): McpTier
    {
        return McpTier::Read;
    }

    public function abilities(): array
    {
        return [Ability::ViewReports];
    }

    public function touches(): string
    {
        return 'Reads lapsed donors and their giving. Drafts messages for you; sends nothing.';
    }

    public function example(): string
    {
        return 'Build an outreach plan for last year\'s donors of $250 or more who haven\'t given yet.';
    }

    public function arguments(): array
    {
        return [
            new Argument('min_amount', 'Only donors who gave at least this last fiscal year, such as 250 or 1,000.00.'),
            new Argument('fund', 'Only donors who gave to this fund last fiscal year: its name or id.'),
        ];
    }

    protected function answer(Request $request): Response
    {
        $input = $request->validate([
            'min_amount' => ['nullable', 'string', 'max:30'],
            'fund' => ['nullable', 'string', 'max:200'],
        ]);

        $money = app(MoneyService::class);
        $currency = app(OrganizationSettingsService::class)->currency();
        $minAmount = trim((string) ($input['min_amount'] ?? ''));

        if ($minAmount !== '' && (! $money->isValid($minAmount) || $money->toCents($minAmount) <= 0)) {
            return Response::error('Give the smallest amount as a number, such as 250 or 1,000.00.');
        }

        $minCents = $minAmount === '' ? null : $money->toCents($minAmount);
        $conditions = $minCents === null
            ? 'Leave min_amount_cents out.'
            : "Pass min_amount_cents: {$minCents} ({$money->format($minCents, $currency)}).";
        $fund = trim((string) ($input['fund'] ?? ''));
        $fundStep = $fund === ''
            ? ''
            : "\n   Only donors to this fund: {$this->untrusted($fund)}. Find its id with list_funds_and_campaigns and pass it as fund_id. If no fund matches, or more than one does, ask me which and stop.";
        $major = $money->format(LapsedDonorService::MAJOR_CENTS, $currency);
        $midLevel = $money->format(LapsedDonorService::MID_LEVEL_CENTS, $currency);

        return Response::text(<<<TEXT
            Build an outreach plan for our LYBUNT donors: those who gave last fiscal year and have not given yet this one.

            1. Call find_lapsed_donors with kind "lybunt". {$conditions}{$fundStep}
               If there is more than one page, read each page before you plan.
            2. Report how many donors there are and what they gave last fiscal year in all, by tier: major ({$major} or more), mid-level ({$midLevel} or more), and annual.
            3. Suggest how to reach each tier: a personal call or visit for major donors, a personal note for mid-level donors, and a letter or email for annual donors. Leave out anyone marked do_not_call, do_not_mail, or do_not_email from that channel, and say how many that leaves out.
            4. For the ten largest, read get_donor_profile if you can, and give each a one-line reason to reach out, grounded in their record.
            5. Draft one short message for each tier. Thank them for last year's gift and say what it made possible, in general terms. Never mention a tier, an amount you have not been given, or that they have lapsed.
            6. End with the link to the LYBUNT view in DonorOS.

            Nothing is sent. Use only the figures the tools return.
            TEXT);
    }
}
