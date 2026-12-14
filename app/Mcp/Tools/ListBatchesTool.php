<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Enums\Ability;
use App\Enums\GiftBatchStatus;
use App\Enums\McpTier;
use App\Mcp\Presenters\RecordPresenter;
use App\Models\GiftBatch;
use App\Services\Mcp\GiftLedgerService;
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

#[Name('list_batches')]
#[Title('List gift batches')]
#[Description(<<<'TEXT'
    Gift batches, the latest first: open (gifts still being keyed as drafts), closed (ready to post), or posted (in the ledger). Each has its gift count and total, its expected count and total from the tally sheet, and its DonorOS link. Use get_batch_detail for one batch's gifts and balance.
    TEXT)]
#[IsReadOnly]
#[IsIdempotent]
#[IsOpenWorld(false)]
final class ListBatchesTool extends DonorOsTool
{
    public function tier(): McpTier
    {
        return McpTier::Read;
    }

    public function abilities(): array
    {
        return [Ability::ManageGifts];
    }

    public function keptArguments(): array
    {
        return ['status', 'page'];
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'status' => $schema->string()->enum(array_column(GiftBatchStatus::cases(), 'value'))->description('Only batches in this state.'),
            'page' => $schema->integer()->min(1)->description('The page of 50 batches, from 1.'),
        ];
    }

    protected function answer(Request $request): ResponseFactory
    {
        $input = $request->validate([
            'status' => ['nullable', Rule::enum(GiftBatchStatus::class)],
            'page' => ['nullable', 'integer', 'min:1', 'max:10000'],
        ]);

        $page = app(GiftLedgerService::class)->batches(
            isset($input['status']) ? GiftBatchStatus::from($input['status']) : null,
            (int) ($input['page'] ?? 1),
        );
        $presenter = app(RecordPresenter::class);

        return Response::structured([
            ...$page->meta(),
            'batches' => $page->items->map(fn (GiftBatch $batch): array => $presenter->batchRow($batch))->all(),
        ]);
    }
}
