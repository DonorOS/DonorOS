<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Actions\Gifts\Data\GiftBatchData;
use App\Actions\Mcp\DraftBatchAction;
use App\Enums\Ability;
use App\Enums\McpTier;
use App\Enums\PaymentMethod;
use App\Exceptions\InvariantViolationException;
use App\Mcp\Contracts\ProposesDraft;
use App\Mcp\Presenters\RecordPresenter;
use App\Models\Campaign;
use App\Models\Fund;
use App\Services\Mcp\Data\DraftProposal;
use App\Services\Mcp\McpAccess;
use App\Services\Money\MoneyService;
use App\Services\Organization\OrganizationSettingsService;
use Carbon\CarbonImmutable;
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

#[Name('stage_draft_batch')]
#[Title('Stage a draft batch')]
#[Description(<<<'TEXT'
    Opens a gift batch for a deposit, with the count and total on the tally sheet so a person can see whether it balances. Gifts keyed into it with add_gift_to_draft_batch stay drafts and count nowhere until a person closes and posts the batch in DonorOS; no tool can. Returns the batch's link.
    TEXT)]
#[IsReadOnly(false)]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
final class StageDraftBatchTool extends DonorOsTool implements ProposesDraft
{
    /**
     * The payment methods a batch can start each row with.
     */
    public const array PAYMENT_METHODS = ['check', 'cash', 'card', 'ach', 'daf', 'other'];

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
        return ['deposit_date', 'default_payment_method', 'default_fund_id', 'default_campaign_id', 'expected_count', 'expected_total_cents'];
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'name' => $schema->string()->max(255)->description('A name a person will recognize, such as "Checks, Dec 12".'),
            'deposit_date' => $schema->string()->format('date')->description('The deposit date, as YYYY-MM-DD. Defaults to today.'),
            'default_payment_method' => $schema->string()->enum(self::PAYMENT_METHODS)->description('How most gifts were paid. Defaults to check.'),
            'default_fund_id' => $schema->integer()->min(1)->description('The fund each gift goes to unless it says otherwise. From list_funds_and_campaigns.'),
            'default_campaign_id' => $schema->integer()->min(1)->description('The campaign each gift counts toward unless it says otherwise.'),
            'expected_count' => $schema->integer()->min(1)->description('How many gifts the deposit holds.'),
            'expected_total_cents' => $schema->integer()->min(1)->description('The deposit total in cents: 125000 is $1,250.00. Add the gifts in cents.'),
        ];
    }

    public function proposal(Request $request): DraftProposal
    {
        $batch = $this->batchFrom($request);

        return DraftProposal::to('Open a gift batch', 'Open the batch', [
            'Name' => $batch->name,
            'Deposit date' => $batch->depositDate === null ? 'Today' : CarbonImmutable::parse($batch->depositDate)->format('M j, Y'),
            'Usual payment method' => $batch->defaultPaymentMethod->getLabel(),
            'Fund' => $batch->defaultFund?->name,
            'Campaign' => $batch->defaultCampaign?->name,
            'Gifts expected' => $batch->expectedCount === null ? null : (string) $batch->expectedCount,
            'Total expected' => $batch->expectedTotalCents === null ? null : app(MoneyService::class)->format($batch->expectedTotalCents, $batch->currency),
        ]);
    }

    /**
     * @throws InvariantViolationException When no fund or campaign has the id given.
     */
    private function batchFrom(Request $request): GiftBatchData
    {
        $input = $request->validate([
            'name' => ['nullable', 'string', 'max:255'],
            'deposit_date' => ['nullable', 'date_format:Y-m-d'],
            'default_payment_method' => ['nullable', 'in:'.implode(',', self::PAYMENT_METHODS)],
            'default_fund_id' => ['nullable', 'integer', 'min:1'],
            'default_campaign_id' => ['nullable', 'integer', 'min:1'],
            'expected_count' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'expected_total_cents' => ['nullable', 'integer', 'min:1'],
        ]);

        $fund = isset($input['default_fund_id']) ? Fund::query()->find((int) $input['default_fund_id']) : null;
        $campaign = isset($input['default_campaign_id']) ? Campaign::query()->find((int) $input['default_campaign_id']) : null;

        if (isset($input['default_fund_id']) && $fund === null) {
            throw new InvariantViolationException("No fund has the id {$input['default_fund_id']}. Use list_funds_and_campaigns to find one.");
        }

        if (isset($input['default_campaign_id']) && $campaign === null) {
            throw new InvariantViolationException("No campaign has the id {$input['default_campaign_id']}. Use list_funds_and_campaigns to find one.");
        }

        return new GiftBatchData(
            name: $input['name'] ?? null,
            depositDate: $input['deposit_date'] ?? null,
            defaultPaymentMethod: PaymentMethod::from($input['default_payment_method'] ?? 'check'),
            defaultFund: $fund,
            defaultCampaign: $campaign,
            expectedCount: isset($input['expected_count']) ? (int) $input['expected_count'] : null,
            expectedTotalCents: isset($input['expected_total_cents']) ? (int) $input['expected_total_cents'] : null,
            currency: app(OrganizationSettingsService::class)->currency(),
        );
    }

    protected function answer(Request $request): Response|ResponseFactory
    {
        $data = $this->batchFrom($request);
        $access = app(McpAccess::class);
        $user = $access->user();

        if ($user === null) {
            return Response::error('This connection is not signed in as an active user.');
        }

        $batch = $this->about(app(DraftBatchAction::class)->stage($data, $user, $access->connection()->name));

        $presenter = app(RecordPresenter::class);

        return Response::structured([
            'review_url' => $presenter->batchUrl($batch->id),
            'batch' => $presenter->batchRow($batch->loadCount('gifts')->loadSum('gifts', 'amount_cents')),
            'next' => 'Key each gift with add_gift_to_draft_batch and this batch_id. A person posts the batch in DonorOS once it balances.',
        ]);
    }
}
