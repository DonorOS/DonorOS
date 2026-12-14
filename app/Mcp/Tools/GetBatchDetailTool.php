<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Enums\Ability;
use App\Enums\McpTier;
use App\Mcp\Presenters\RecordPresenter;
use App\Models\GiftBatch;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('get_batch_detail')]
#[Title('Get batch detail')]
#[Description(<<<'TEXT'
    One gift batch: its defaults, its balance against the expected count and total, what it designates to each fund, gifts that may be keyed twice (same donor and check number), and its gifts in the order they were keyed. A person posts a batch in DonorOS; no tool can.
    TEXT)]
#[IsReadOnly]
#[IsIdempotent]
#[IsOpenWorld(false)]
final class GetBatchDetailTool extends DonorOsTool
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
        return ['batch_id', 'page'];
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'batch_id' => $schema->integer()->min(1)->required()->description('The batch\'s id, from list_batches.'),
            'page' => $schema->integer()->min(1)->description('The page of 50 gifts, from 1.'),
        ];
    }

    protected function answer(Request $request): Response|ResponseFactory
    {
        $input = $request->validate([
            'batch_id' => ['required', 'integer', 'min:1'],
            'page' => ['nullable', 'integer', 'min:1', 'max:10000'],
        ]);

        $batch = GiftBatch::query()->find((int) $input['batch_id']);

        if ($batch === null) {
            return Response::error("No batch has the id {$input['batch_id']}. Use list_batches to find one.");
        }

        return Response::structured(app(RecordPresenter::class)->batchDetail($this->about($batch), (int) ($input['page'] ?? 1)));
    }
}
