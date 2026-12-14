<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Enums\Ability;
use App\Enums\McpTier;
use App\Mcp\Presenters\RecordPresenter;
use App\Models\Gift;
use App\Services\Mcp\GiftLedgerService;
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

#[Name('list_gifts')]
#[Title('List gifts')]
#[Description(<<<'TEXT'
    Gifts in the ledger, the latest first, by donor, fund, campaign, batch, dates, or amount, or only standing gifts no receipt acknowledges yet. Posted gifts by default; a reversal is its own entry with a negative amount, so sums net out. Returns the sum of every matching gift by currency, and at most 50 gifts a page, each with its designations and DonorOS link.
    TEXT)]
#[IsReadOnly]
#[IsIdempotent]
#[IsOpenWorld(false)]
final class ListGiftsTool extends DonorOsTool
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
        return ['donor_id', 'fund_id', 'campaign_id', 'batch_id', 'from', 'to', 'status', 'unacknowledged', 'min_amount_cents', 'page'];
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'donor_id' => $schema->integer()->min(1)->description('Only this constituent\'s gifts.'),
            'fund_id' => $schema->integer()->min(1)->description('Only gifts designated in part or whole to this fund.'),
            'campaign_id' => $schema->integer()->min(1)->description('Only gifts designated in part or whole to this campaign.'),
            'batch_id' => $schema->integer()->min(1)->description('Only gifts in this batch.'),
            'from' => $schema->string()->format('date')->description('Only gifts on or after this date, as YYYY-MM-DD.'),
            'to' => $schema->string()->format('date')->description('Only gifts on or before this date, as YYYY-MM-DD.'),
            'status' => $schema->string()->enum(['posted', 'draft', 'all'])->description('Posted gifts are the ledger. Drafts wait in open batches. Defaults to posted.'),
            'unacknowledged' => $schema->boolean()->description('Only standing gifts that no receipt in force acknowledges: the thank-you queue.'),
            'min_amount_cents' => $schema->integer()->min(1)->description('Only gifts of at least this, in cents: 50000 is $500.00.'),
            'page' => $schema->integer()->min(1)->description('The page of 50 gifts, from 1.'),
        ];
    }

    protected function answer(Request $request): ResponseFactory
    {
        $input = $request->validate([
            'donor_id' => ['nullable', 'integer', 'min:1'],
            'fund_id' => ['nullable', 'integer', 'min:1'],
            'campaign_id' => ['nullable', 'integer', 'min:1'],
            'batch_id' => ['nullable', 'integer', 'min:1'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'status' => ['nullable', 'in:posted,draft,all'],
            'unacknowledged' => ['nullable', 'boolean'],
            'min_amount_cents' => ['nullable', 'integer', 'min:1'],
            'page' => ['nullable', 'integer', 'min:1', 'max:10000'],
        ]);

        $ledger = app(GiftLedgerService::class);
        $presenter = app(RecordPresenter::class);

        ['page' => $page, 'totals' => $totals] = $ledger->gifts([
            'donor_id' => isset($input['donor_id']) ? (int) $input['donor_id'] : null,
            'fund_id' => isset($input['fund_id']) ? (int) $input['fund_id'] : null,
            'campaign_id' => isset($input['campaign_id']) ? (int) $input['campaign_id'] : null,
            'batch_id' => isset($input['batch_id']) ? (int) $input['batch_id'] : null,
            'from' => $input['from'] ?? null,
            'to' => $input['to'] ?? null,
            'status' => $input['status'] ?? null,
            'unacknowledged' => (bool) ($input['unacknowledged'] ?? false),
            'min_amount_cents' => isset($input['min_amount_cents']) ? (int) $input['min_amount_cents'] : null,
        ], (int) ($input['page'] ?? 1));

        $acknowledged = array_flip($ledger->acknowledgedAmong($page->items->map(fn (Gift $gift): int => $gift->id)->all()));

        return Response::structured([
            ...$page->meta(),
            'sum_of_all_matching' => $presenter->totals($totals),
            'gifts' => $page->items->map(fn (Gift $gift): array => $presenter->giftRow($gift, acknowledged: isset($acknowledged[$gift->id])))->all(),
        ]);
    }
}
