<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Enums\Ability;
use App\Enums\McpTier;
use App\Mcp\Presenters\RecordPresenter;
use App\Models\Constituent;
use App\Services\Constituents\Data\DuplicatePair;
use App\Services\DataHealth\Checks\LikelyDuplicatesCheck;
use App\Services\DataHealth\Data\DataHealthFinding;
use App\Services\DataHealth\DataHealthService;
use App\Services\Mcp\ReviewListService;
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

#[Name('get_data_health')]
#[Title('Get data health')]
#[Description(<<<'TEXT'
    What the checks of the records on file found: likely duplicates, this year's donors whom a receipt could reach neither by email nor by mail, constituents marked deceased with a recurring gift, a pledge, or a task still open, constituents with no way to be reached, people with half a name, and records nothing has happened with for three years. With no check, the count for each. With a check, a page of its records, each with what is particular to it. Likely duplicates come as pairs, with what the two share. Merging a pair or setting it aside is done by a person in DonorOS.
    TEXT)]
#[IsReadOnly]
#[IsIdempotent]
#[IsOpenWorld(false)]
final class GetDataHealthTool extends DonorOsTool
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
        return ['check', 'page'];
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'check' => $schema->string()->enum(app(DataHealthService::class)->keys())->description('The check whose records to list. Leave out for the count of each check.'),
            'page' => $schema->integer()->min(1)->description('The page of 50 records or pairs, from 1.'),
        ];
    }

    protected function answer(Request $request): ResponseFactory
    {
        $health = app(DataHealthService::class);

        $input = $request->validate([
            'check' => ['nullable', Rule::in($health->keys())],
            'page' => ['nullable', 'integer', 'min:1', 'max:10000'],
        ]);

        $check = isset($input['check']) ? $health->find((string) $input['check']) : null;

        if ($check === null) {
            return Response::structured([
                'still_comparing_for_duplicates' => $health->isChecking(),
                'review_url' => route('filament.app.pages.data-health'),
                'checks' => array_map(fn (DataHealthFinding $finding): array => [
                    'check' => $finding->key,
                    'label' => $finding->label,
                    'description' => $finding->description,
                    'count' => $finding->count,
                    'counted_in' => $this->isDuplicates($finding->key) ? 'pairs' : 'records',
                    'review_url' => $this->reviewUrl($finding->key),
                ], $health->summary()),
            ]);
        }

        $lists = app(ReviewListService::class);
        $presenter = app(RecordPresenter::class);
        $pageNumber = (int) ($input['page'] ?? 1);

        $about = [
            'check' => $check->key(),
            'label' => $check->label(),
            'description' => $check->description(),
        ];

        if ($this->isDuplicates($check->key())) {
            $page = $lists->likelyDuplicates($pageNumber);

            return Response::structured([
                ...$about,
                'still_comparing_for_duplicates' => $health->isChecking(),
                ...$page->meta(),
                'review_url' => $this->reviewUrl($check->key()),
                'pairs' => $page->items->map(fn (DuplicatePair $pair): array => $presenter->duplicatePair($pair))->all(),
            ]);
        }

        $page = $lists->records($check, $pageNumber);

        return Response::structured([
            ...$about,
            ...$page->meta(),
            'review_url' => $this->reviewUrl($check->key()),
            'records' => $page->items->map(fn (Constituent $record): array => [
                ...$presenter->outreachRow($record),
                'finding' => $check->detail($record),
            ])->all(),
        ]);
    }

    private function isDuplicates(string $key): bool
    {
        return $key === LikelyDuplicatesCheck::KEY;
    }

    /**
     * Where a person reviews the check in the workspace. Duplicates are
     * reviewed two at a time, on a page of their own.
     */
    private function reviewUrl(string $key): string
    {
        return $this->isDuplicates($key)
            ? route('filament.app.pages.data-health.duplicates')
            : route('filament.app.pages.data-health', ['check' => $key]);
    }
}
