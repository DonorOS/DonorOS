<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Enums\Ability;
use App\Enums\McpTier;
use App\Mcp\Presenters\RecordPresenter;
use App\Models\Gift;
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

#[Name('get_gift_detail')]
#[Title('Get gift detail')]
#[Description(<<<'TEXT'
    One gift: its donor, designations, tax-deductible amount, and soft credits, whether it was reversed or adjusted, each receipt that lists it, and, when none is in force, how a receipt could reach the donor. A person issues, voids, and sends receipts in DonorOS; no tool can.
    TEXT)]
#[IsReadOnly]
#[IsIdempotent]
#[IsOpenWorld(false)]
final class GetGiftDetailTool extends DonorOsTool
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
        return ['gift_id'];
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'gift_id' => $schema->integer()->min(1)->required()->description('The gift\'s id, from list_gifts.'),
        ];
    }

    protected function answer(Request $request): Response|ResponseFactory
    {
        $input = $request->validate([
            'gift_id' => ['required', 'integer', 'min:1'],
        ]);

        $gift = Gift::query()
            ->with(['donor', 'designations.fund', 'designations.campaign', 'softCredits.constituent', 'receipts', 'reversals', 'replacement'])
            ->find((int) $input['gift_id']);

        if ($gift === null) {
            return Response::error("No gift has the id {$input['gift_id']}. Use list_gifts to find one.");
        }

        return Response::structured(app(RecordPresenter::class)->giftDetail($this->about($gift)));
    }
}
