<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Enums\Ability;
use App\Enums\McpTier;
use App\Mcp\Presenters\RecordPresenter;
use App\Services\Mcp\LapsedDonorService;
use App\Services\Organization\OrganizationSettingsService;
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

#[Name('find_lapsed_donors')]
#[Title('Find lapsed donors')]
#[Description(<<<'TEXT'
    Donors who gave before and have not given since, by fiscal year. LYBUNT: gave last fiscal year but not yet this one. SYBUNT: gave in some earlier year but neither last fiscal year nor this one. Largest giving first, each with what they gave then, their last gift date, a tier (major, mid-level, or annual), and their contact details. Optionally only donors who gave at least an amount, or who gave to one fund.
    TEXT)]
#[IsReadOnly]
#[IsIdempotent]
#[IsOpenWorld(false)]
final class FindLapsedDonorsTool extends DonorOsTool
{
    public function tier(): McpTier
    {
        return McpTier::Read;
    }

    public function abilities(): array
    {
        return [Ability::ViewReports];
    }

    public function keptArguments(): array
    {
        return ['kind', 'min_amount_cents', 'fund_id', 'page'];
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'kind' => $schema->string()->enum(['lybunt', 'sybunt'])->description('lybunt (the default) or sybunt.'),
            'min_amount_cents' => $schema->integer()->min(1)->description('Only donors whose giving in the year they gave reached this, in cents: 25000 is $250.00.'),
            'fund_id' => $schema->integer()->min(1)->description('Only donors who gave to this fund in the year they gave. Find ids with list_funds_and_campaigns.'),
            'page' => $schema->integer()->min(1)->description('The page of 50 donors, from 1.'),
        ];
    }

    protected function answer(Request $request): ResponseFactory
    {
        $input = $request->validate([
            'kind' => ['nullable', 'in:lybunt,sybunt'],
            'min_amount_cents' => ['nullable', 'integer', 'min:1'],
            'fund_id' => ['nullable', 'integer', 'min:1'],
            'page' => ['nullable', 'integer', 'min:1', 'max:10000'],
        ]);

        $kind = $input['kind'] ?? 'lybunt';
        $lapsed = app(LapsedDonorService::class);
        $presenter = app(RecordPresenter::class);
        $currency = app(OrganizationSettingsService::class)->currency();
        ['reference' => $reference, 'since' => $since] = $lapsed->periods($kind);

        ['page' => $page, 'total_cents' => $totalCents] = $lapsed->find(
            $kind,
            isset($input['min_amount_cents']) ? (int) $input['min_amount_cents'] : null,
            isset($input['fund_id']) ? (int) $input['fund_id'] : null,
            (int) ($input['page'] ?? 1),
        );

        return Response::structured([
            'kind' => $kind,
            'gave_between' => ['from' => $reference->from, 'to' => $reference->to],
            'not_since' => ['from' => $since->from, 'to' => $since->to],
            'currency' => $currency,
            ...$presenter->money('their_giving_then', $totalCents, $currency),
            ...$page->meta(),
            'review_url' => route('filament.app.pages.reports.lybunt'),
            'donors' => $page->items->map(fn (array $row): array => [
                'id' => $row['donor']->id,
                'name' => $row['donor']->display_name,
                'household' => $row['donor']->household?->name,
                'email' => $row['donor']->primaryEmail?->email,
                'phone' => $row['donor']->primaryPhone?->number,
                'do_not_email' => $row['donor']->do_not_email,
                'do_not_mail' => $row['donor']->do_not_mail,
                'do_not_call' => $row['donor']->do_not_call,
                ...$presenter->money('gave_then', $row['lapsed']->previousCents, $currency),
                'tier' => LapsedDonorService::tier($row['lapsed']->previousCents),
                'last_gift_on' => $row['lapsed']->lastGiftOn->toDateString(),
                'url' => $presenter->donorUrl($row['donor']->id),
            ])->all(),
        ]);
    }
}
