<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Actions\Mcp\Data\DraftGiftData;
use App\Actions\Mcp\DraftBatchAction;
use App\Enums\Ability;
use App\Enums\McpTier;
use App\Enums\PaymentMethod;
use App\Mcp\Presenters\RecordPresenter;
use App\Models\Campaign;
use App\Models\Constituent;
use App\Models\Fund;
use App\Models\GiftBatch;
use App\Services\Gifts\DuplicateCheckService;
use App\Services\Gifts\GiftBatchSummaryService;
use App\Services\Mcp\McpAccess;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('add_gift_to_draft_batch')]
#[Title('Add a gift to a draft batch')]
#[Description(<<<'TEXT'
    Keys one gift into an open batch as a draft: the donor's id, the amount in cents, and anything that differs from the batch's defaults. It refuses a batch that is closed or posted. Before adding a check, it warns of one with the same donor and check number. Returns the gift's link and where the batch now stands against its tally.
    TEXT)]
#[IsReadOnly(false)]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
final class AddGiftToDraftBatchTool extends DonorOsTool
{
    public function tier(): McpTier
    {
        return McpTier::Draft;
    }

    public function abilities(): array
    {
        return [Ability::ManageGifts];
    }

    public function keptArguments(): array
    {
        return ['batch_id', 'donor_id', 'amount_cents', 'gift_date', 'payment_method', 'fund_id', 'campaign_id', 'allow_possible_duplicate'];
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'batch_id' => $schema->integer()->min(1)->required()->description('The open batch, from stage_draft_batch or list_batches.'),
            'donor_id' => $schema->integer()->min(1)->required()->description('The donor\'s id, from search_donors or create_donor.'),
            'amount_cents' => $schema->integer()->min(1)->required()->description('The amount in cents: 25000 is $250.00.'),
            'gift_date' => $schema->string()->format('date')->description('The date on the gift, as YYYY-MM-DD. Defaults to the deposit date.'),
            'payment_method' => $schema->string()->enum(StageDraftBatchTool::PAYMENT_METHODS)->description('Defaults to the batch\'s.'),
            'check_number' => $schema->string()->max(50)->description('The check number, for a check.'),
            'fund_id' => $schema->integer()->min(1)->description('Defaults to the batch\'s fund, then the organization\'s default fund.'),
            'campaign_id' => $schema->integer()->min(1)->description('Defaults to the batch\'s campaign.'),
            'memo' => $schema->string()->max(1000)->description('A memo line, as written on the check.'),
            'allow_possible_duplicate' => $schema->boolean()->description('Add it even though a gift with the same donor and check number is on file. Only after the person confirms it is a different gift.'),
        ];
    }

    protected function answer(Request $request): Response|ResponseFactory
    {
        $input = $request->validate([
            'batch_id' => ['required', 'integer', 'min:1'],
            'donor_id' => ['required', 'integer', 'min:1'],
            'amount_cents' => ['required', 'integer', 'min:1', 'max:100000000000'],
            'gift_date' => ['nullable', 'date_format:Y-m-d'],
            'payment_method' => ['nullable', 'in:'.implode(',', StageDraftBatchTool::PAYMENT_METHODS)],
            'check_number' => ['nullable', 'string', 'max:50'],
            'fund_id' => ['nullable', 'integer', 'min:1'],
            'campaign_id' => ['nullable', 'integer', 'min:1'],
            'memo' => ['nullable', 'string', 'max:1000'],
            'allow_possible_duplicate' => ['nullable', 'boolean'],
        ]);

        $batch = GiftBatch::query()->find((int) $input['batch_id']);
        $donor = Constituent::query()->find((int) $input['donor_id']);
        $fund = isset($input['fund_id']) ? Fund::query()->find((int) $input['fund_id']) : null;
        $campaign = isset($input['campaign_id']) ? Campaign::query()->find((int) $input['campaign_id']) : null;

        if ($batch === null) {
            return Response::error("No batch has the id {$input['batch_id']}. Use list_batches to find one.");
        }

        if ($donor === null) {
            return Response::error("No constituent has the id {$input['donor_id']}. Use search_donors to find one.");
        }

        if (isset($input['fund_id']) && $fund === null) {
            return Response::error("No fund has the id {$input['fund_id']}. Use list_funds_and_campaigns to find one.");
        }

        if (isset($input['campaign_id']) && $campaign === null) {
            return Response::error("No campaign has the id {$input['campaign_id']}. Use list_funds_and_campaigns to find one.");
        }

        $this->about($batch);
        $presenter = app(RecordPresenter::class);
        $checkNumber = filled($input['check_number'] ?? null) ? trim((string) $input['check_number']) : null;
        $duplicate = app(DuplicateCheckService::class)->find($donor->id, $checkNumber, $batch);

        if ($duplicate !== null && ! ($input['allow_possible_duplicate'] ?? false)) {
            return Response::error("Gift {$duplicate->giftId} has the same donor and check number. Ask the person whether this is a different gift, and add it with allow_possible_duplicate only if it is: {$presenter->giftUrl($duplicate->giftId)}");
        }

        $user = app(McpAccess::class)->user();

        if ($user === null) {
            return Response::error('This connection is not signed in as an active user.');
        }

        $gift = app(DraftBatchAction::class)->addGift(new DraftGiftData(
            batch: $batch,
            donor: $donor,
            amountCents: (int) $input['amount_cents'],
            giftDate: $input['gift_date'] ?? null,
            paymentMethod: isset($input['payment_method']) ? PaymentMethod::from($input['payment_method']) : null,
            checkNumber: $checkNumber,
            fund: $fund,
            campaign: $campaign,
            memo: $input['memo'] ?? null,
        ), $user);

        $summary = app(GiftBatchSummaryService::class)->for($batch->refresh());

        return Response::structured([
            'review_url' => $presenter->batchUrl($batch->id),
            'gift' => $presenter->giftRow($gift->load(['donor', 'designations.fund', 'designations.campaign'])),
            'batch' => [
                'gift_count' => $summary->count,
                ...$presenter->money('total', $summary->totalCents, $batch->currency),
                'count_difference' => $summary->countDifference,
                ...($summary->totalDifferenceCents === null ? ['total_difference_cents' => null] : $presenter->money('total_difference', $summary->totalDifferenceCents, $batch->currency)),
                'balanced' => $summary->isBalanced,
            ],
            'next' => 'The gift is a draft in the batch. A person reviews the batch in DonorOS and posts it once it balances.',
        ]);
    }
}
