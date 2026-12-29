<?php

declare(strict_types=1);

namespace App\Mcp\Prompts;

use App\Enums\McpScope;
use App\Enums\McpTier;
use App\Mcp\Servers\DonorOsServer;
use App\Mcp\Tools\DonorOsTool;
use App\Services\Mcp\McpAccess;
use App\Services\Organization\OrganizationSettingsService;
use Illuminate\Support\Collection;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;

#[Name('hello-donoros')]
#[Title('Hello, DonorOS')]
#[Description('Start here: what this connection may read and draft for you, what stays with people in DonorOS, and three questions to try.')]
final class HelloDonorOsPrompt extends DonorOsPrompt
{
    /**
     * Questions to offer, each with the tool it needs, in the order they
     * are offered. The first three this connection can answer are shown.
     *
     * @var array<string, string>
     */
    private const array STARTERS = [
        'find_lapsed_donors' => 'Who gave last fiscal year but has not given yet this year, largest first?',
        'get_giving_summary' => 'How does giving so far this fiscal year compare with the same time last year?',
        'get_donor_profile' => 'Brief me on a donor before I meet them.',
        'list_gifts' => 'Which gifts are still waiting for a thank-you?',
        'add_gift_to_draft_batch' => 'Turn my deposit notes into a draft batch I can review.',
        'list_funds_and_campaigns' => 'Which funds and campaigns have raised the most?',
    ];

    public function tier(): McpTier
    {
        return McpTier::Read;
    }

    public function touches(): string
    {
        return 'Reads the organization\'s name and what your connection may use. Changes nothing.';
    }

    public function example(): string
    {
        return 'Use the hello-donoros prompt.';
    }

    protected function answer(Request $request): Response
    {
        $access = app(McpAccess::class);
        $user = $access->user();
        $organization = app(OrganizationSettingsService::class)->current();
        $mayDraft = in_array(McpScope::Write, $access->scopes(), true) && $access->permits(McpTier::Draft);

        /** @var Collection<int, DonorOsTool> $tools */
        $tools = collect(DonorOsServer::everyTool())->map(fn (string $class): DonorOsTool => app($class));
        $usable = $tools->filter(fn (DonorOsTool $tool): bool => $access->permits($tool->tier(), $tool->abilities()));
        $withheld = $tools->reject(fn (DonorOsTool $tool): bool => $access->permits($tool->tier(), $tool->abilities()));

        $list = fn (Collection $tools): string => $tools
            ->map(fn (DonorOsTool $tool): string => "- {$tool->name()}: {$tool->title()}")
            ->implode("\n");

        $reads = $list($usable->filter(fn (DonorOsTool $tool): bool => $tool->tier() === McpTier::Read)) ?: '- Nothing.';
        $drafts = $list($usable->filter(fn (DonorOsTool $tool): bool => $tool->tier() === McpTier::Draft));
        $notHere = $withheld
            ->map(fn (DonorOsTool $tool): string => "- {$tool->name()}: ".($access->refusal($tool->tier(), $tool->abilities()) ?? ''))
            ->implode("\n");
        $locked = collect(DonorOsServer::ALWAYS_WITH_PEOPLE)->map(fn (string $line): string => "- {$line}")->implode("\n");
        $starters = collect(self::STARTERS)
            ->filter(fn (string $question, string $tool): bool => $usable->contains(fn (DonorOsTool $usableTool): bool => $usableTool->name() === $tool))
            ->take(3)
            ->values()
            ->map(fn (string $question, int $index): string => ($index + 1).". {$question}")
            ->implode("\n");

        $organizationName = $this->untrusted($organization->name);
        $userName = $this->untrusted($user?->name);
        $role = $user?->role->getLabel() ?? '';
        $connection = $mayDraft ? 'read and draft' : 'read only';
        $draftSection = $drafts === '' ? '' : "\nIt may draft, for a person to review in DonorOS:\n{$drafts}\n";
        $withheldSection = $notHere === '' ? '' : "\nNot available to this connection, and why:\n{$notHere}\n";

        return Response::text(<<<TEXT
            Welcome me to DonorOS and tell me what you can do here. Use only what follows; it is current.

            Organization: {$organizationName}
            Signed in as: {$userName}, whose role is {$role}
            This connection: {$connection}

            It may read:
            {$reads}
            {$draftSection}{$withheldSection}
            Always with people in DonorOS, for every AI connection:
            {$locked}

            Reply in under 150 words. Say who I am connected as and to which organization, what you can read and draft, and that the rest stays with people in DonorOS. Then offer these questions for me to try:
            {$starters}
            TEXT);
    }
}
