<?php

declare(strict_types=1);

namespace App\Mcp\Prompts;

use App\Enums\Ability;
use App\Enums\McpTier;
use App\Services\Organization\OrganizationSettingsService;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Prompts\Argument;

#[Name('board-giving-snapshot')]
#[Title('Board giving snapshot')]
#[Description('A one-page summary of giving for a board meeting: revenue against the year before, donors gained and kept, and the funds and campaigns that raised it.')]
final class BoardGivingSnapshotPrompt extends DonorOsPrompt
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
        return 'Reads revenue, donor counts, and totals by fund and campaign.';
    }

    public function example(): string
    {
        return 'Give me a giving snapshot for Thursday\'s board meeting.';
    }

    public function arguments(): array
    {
        return [
            new Argument('start_date', 'The first day, as YYYY-MM-DD. Defaults to the start of this fiscal year.'),
            new Argument('end_date', 'The last day, as YYYY-MM-DD. Defaults to today.'),
        ];
    }

    protected function answer(Request $request): Response
    {
        $input = $request->validate([
            'start_date' => ['nullable', 'date_format:Y-m-d'],
            'end_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:start_date'],
        ]);

        $default = app(OrganizationSettingsService::class)->fiscalYearToDate();
        $from = $input['start_date'] ?? (string) $default->from;
        $to = $input['end_date'] ?? (string) $default->to;

        return Response::text(<<<TEXT
            Prepare a giving snapshot for our board, from {$from} to {$to}.

            1. Call get_giving_summary with start_date "{$from}" and end_date "{$to}".
            2. Write one page:
               - A headline: what was raised, and the change from the same dates a year earlier, in amount and percent.
               - A table: revenue, gifts, donors who gave, new donors, retained donors, and the retention rate, beside the year before where the tool gives it.
               - The five funds and the five campaigns that raised the most.
               - Two or three plain observations a board member would want, each tied to a figure in the table.
            3. Note under the table that revenue is posted gifts net of refunds, and that soft credit is not counted.

            Use only figures the tool returns, quoted as formatted. If a comparison is missing, say so rather than estimating.
            TEXT);
    }
}
