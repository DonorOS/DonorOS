<?php

declare(strict_types=1);

namespace App\Mcp\Prompts;

use App\Enums\Ability;
use App\Enums\McpTier;
use Carbon\CarbonImmutable;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Prompts\Argument;

#[Name('year-end-stewardship-audit')]
#[Title('Year-end stewardship audit')]
#[Description('A checklist before year-end receipts and appeals: gifts still waiting for a thank-you, donors who cannot be reached, batches not yet posted, records to put right, and lapsed donors to invite back.')]
final class YearEndStewardshipAuditPrompt extends DonorOsPrompt
{
    public function tier(): McpTier
    {
        return McpTier::Read;
    }

    public function abilities(): array
    {
        return [Ability::ViewConstituents, Ability::ManageGifts, Ability::ViewReports];
    }

    public function touches(): string
    {
        return 'Reads gifts, batches, donors\' contact details, the data health checks, and lapsed donors.';
    }

    public function example(): string
    {
        return 'Run the year-end stewardship audit for 2026.';
    }

    public function arguments(): array
    {
        return [
            new Argument('year', 'The calendar year statements cover, such as 2026. Defaults to this year.'),
        ];
    }

    protected function answer(Request $request): Response
    {
        $input = $request->validate(['year' => ['nullable', 'integer', 'min:2000', 'max:2100']]);
        $year = (int) ($input['year'] ?? CarbonImmutable::today()->year);

        return Response::text(<<<TEXT
            Run a year-end stewardship audit for {$year}, so that receipts, statements, and the year-end appeal go out right.

            1. Thank-you queue: list_gifts with unacknowledged true, from "{$year}-01-01" to "{$year}-12-31". Give the count, the total, and the ten largest, each with its link.
            2. Unposted gifts: list_batches with status "open", then "closed". Each batch's gifts count nowhere, and are not receipted, until a person posts it. List each with its count, total, and link.
            3. Donors who cannot be reached: search_donors with missing "email", then "mailing_address", and min_lifetime_cents 1. Say how many of each, and list the twenty who gave most.
            4. Records to put right first: get_data_health with no arguments. Report each check that found something, with its count and link. Then call it with check "cannot-be-receipted", which lists this calendar year's donors a receipt could reach neither by email nor by mail, and with check "likely-duplicates", whose pairs would each be sent a statement of their own. List the first twenty of each. Merging a pair is done by a person in DonorOS.
            5. Lapsed donors to invite back: find_lapsed_donors with kind "lybunt", and the count and total.
            6. Close with a checklist, most urgent first, each item with its link in DonorOS.

            Statements cover the calendar year. Receipts are issued by a person in DonorOS; say so rather than offering to issue one. Use only the figures the tools return.
            TEXT);
    }
}
