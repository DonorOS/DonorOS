<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Enums\Ability;
use App\Enums\McpTier;
use App\Enums\StewardshipCueType;
use App\Mcp\Presenters\RecordPresenter;
use App\Models\Constituent;
use App\Services\Mcp\ReviewListService;
use App\Services\Organization\OrganizationSettingsService;
use App\Services\Stewardship\Data\StewardshipCue;
use App\Services\Stewardship\StewardshipCuesService;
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

#[Name('get_stewardship_cues')]
#[Title('Get stewardship cues')]
#[Description(<<<'TEXT'
    The donors worth getting in touch with now: first-time donors from the last twelve months not yet receipted, donors who gave last fiscal year and not yet this one, recurring gifts that failed or are past due, and active recurring gifts whose card has expired or expires within 60 days. With no cue, each cue with how many it concerns and what takes a donor off it. With a cue, a page of its donors with their contact details, what they have asked not to receive, and what they gave. A cue is a live count: nothing is stored, and no task is created. A first-time donor leaves their cue when a person issues a receipt that lists the gift, not when they are called.
    TEXT)]
#[IsReadOnly]
#[IsIdempotent]
#[IsOpenWorld(false)]
final class GetStewardshipCuesTool extends DonorOsTool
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
        return ['cue', 'page'];
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'cue' => $schema->string()->enum(array_column(StewardshipCueType::cases(), 'value'))->description('The cue whose donors to list. Leave out for the count of each cue.'),
            'page' => $schema->integer()->min(1)->description('The page of 50 donors, from 1.'),
        ];
    }

    protected function answer(Request $request): ResponseFactory
    {
        $input = $request->validate([
            'cue' => ['nullable', Rule::enum(StewardshipCueType::class)],
            'page' => ['nullable', 'integer', 'min:1', 'max:10000'],
        ]);

        $cues = app(StewardshipCuesService::class);
        $cue = isset($input['cue']) ? $cues->find((string) $input['cue']) : null;

        if ($cue === null) {
            return Response::structured([
                'cues' => array_map(fn (StewardshipCue $cue): array => $this->describe($cue), $cues->cues()),
            ]);
        }

        $presenter = app(RecordPresenter::class);
        $currency = app(OrganizationSettingsService::class)->currency();
        $page = app(ReviewListService::class)->donors($cue->type, (int) ($input['page'] ?? 1));

        // What `period_cents` holds differs by cue, so the answer names it.
        $gave = $cue->type === StewardshipCueType::LapsedDonors ? 'gave_last_fiscal_year' : 'gave_last_twelve_months';

        return Response::structured([
            ...$this->describe($cue),
            'currency' => $currency,
            ...$page->meta(),
            'donors' => $page->items->map(fn (Constituent $donor): array => [
                ...$presenter->outreachRow($donor),
                ...$presenter->money($gave, (int) $donor->getAttribute('period_cents'), $currency),
                ...match ($cue->type) {
                    StewardshipCueType::FirstTimeDonors => ['first_gift_on' => substr((string) $donor->getAttribute('first_gift_on'), 0, 10)],
                    StewardshipCueType::RecurringAttention => ['recurring_gifts_needing_attention' => (int) $donor->getAttribute('troubled_plans_count')],
                    StewardshipCueType::ExpiringCards => ['recurring_gifts_with_an_expiring_card' => (int) $donor->getAttribute('expiring_cards_count')],
                    StewardshipCueType::LapsedDonors => [],
                },
            ])->all(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function describe(StewardshipCue $cue): array
    {
        return [
            'cue' => $cue->key,
            'label' => $cue->label,
            'count' => $cue->count,
            'sentence' => $cue->sentence,
            'who' => $cue->type->who(),
            'cleared_by' => $cue->clearedBy,
            'review_url' => route(match ($cue->type) {
                StewardshipCueType::FirstTimeDonors => 'filament.app.pages.reports.first-time-donors',
                StewardshipCueType::LapsedDonors => 'filament.app.pages.reports.lybunt',
                StewardshipCueType::RecurringAttention => 'filament.app.pages.reports.recurring-attention',
                StewardshipCueType::ExpiringCards => 'filament.app.pages.reports.expiring-cards',
            }),
        ];
    }
}
