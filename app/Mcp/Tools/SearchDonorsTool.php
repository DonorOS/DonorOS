<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Enums\Ability;
use App\Enums\McpTier;
use App\Mcp\Presenters\RecordPresenter;
use App\Models\Constituent;
use App\Services\Mcp\DonorDirectoryService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('search_donors')]
#[Title('Search donors')]
#[Description(<<<'TEXT'
    Find constituents (people and organizations) by name, email, or household name, and optionally only those missing an email, a phone, or a mailing address, or whose lifetime giving reaches an amount. Each result has its id, contact details, lifetime giving in cents and formatted, last gift date, and its DonorOS link. Use get_donor_profile with an id for the full record. Archived constituents are left out unless asked for.
    TEXT)]
#[IsReadOnly]
#[IsIdempotent]
#[IsOpenWorld(false)]
final class SearchDonorsTool extends DonorOsTool
{
    public function tier(): McpTier
    {
        return McpTier::Read;
    }

    public function abilities(): array
    {
        return [Ability::ViewConstituents];
    }

    public function keptArguments(): array
    {
        return ['missing', 'min_lifetime_cents', 'include_archived', 'page'];
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'query' => $schema->string()->max(200)->description('Words to find in a name, an email address, or a household name, in any order. Leave out to list everyone who matches the other conditions.'),
            'missing' => $schema->string()->enum(DonorDirectoryService::MISSING)->description('Only constituents with no email, no phone, or no mailing address of their own or their household\'s.'),
            'min_lifetime_cents' => $schema->integer()->min(1)->description('Only donors whose lifetime giving reaches this, in cents: 100000 is $1,000.00. Sorts the largest first.'),
            'include_archived' => $schema->boolean()->description('Include archived constituents. Defaults to false.'),
            'page' => $schema->integer()->min(1)->description('The page of 50 results, from 1.'),
        ];
    }

    protected function answer(Request $request): ResponseFactory
    {
        $input = $request->validate([
            'query' => ['nullable', 'string', 'max:200'],
            'missing' => ['nullable', Rule::in(DonorDirectoryService::MISSING)],
            'min_lifetime_cents' => ['nullable', 'integer', 'min:1'],
            'include_archived' => ['nullable', 'boolean'],
            'page' => ['nullable', 'integer', 'min:1', 'max:10000'],
        ]);

        $page = app(DonorDirectoryService::class)->search(
            query: $input['query'] ?? null,
            missing: $input['missing'] ?? null,
            minLifetimeCents: isset($input['min_lifetime_cents']) ? (int) $input['min_lifetime_cents'] : null,
            includeArchived: (bool) ($input['include_archived'] ?? false),
            page: (int) ($input['page'] ?? 1),
        );

        $presenter = app(RecordPresenter::class);

        return Response::structured([
            ...$page->meta(),
            'donors' => $page->items->map(fn (Constituent $donor): array => $presenter->donorRow($donor))->all(),
        ]);
    }
}
