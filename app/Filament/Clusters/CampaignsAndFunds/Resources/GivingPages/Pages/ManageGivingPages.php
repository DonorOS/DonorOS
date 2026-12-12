<?php

declare(strict_types=1);

namespace App\Filament\Clusters\CampaignsAndFunds\Resources\GivingPages\Pages;

use App\Actions\Archiving\ArchiveRecordAction;
use App\Actions\GivingPages\Data\GivingPageData;
use App\Actions\GivingPages\ManageGivingPagesAction;
use App\Enums\Ability;
use App\Filament\Clusters\CampaignsAndFunds\CampaignsAndFundsCluster;
use App\Filament\Clusters\CampaignsAndFunds\Resources\GivingPages\GivingPageResource;
use App\Filament\Concerns\ReportsInvariantViolations;
use App\Models\Campaign;
use App\Models\Fund;
use App\Models\GivingPage;
use App\Services\GivingPages\GivingPageService;
use App\Services\Money\MoneyService;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ManageRecords;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Contracts\View\View;

final class ManageGivingPages extends ManageRecords
{
    use ReportsInvariantViolations;

    protected static string $resource = GivingPageResource::class;

    /**
     * What each page has raised, read once for the table.
     *
     * @var array<int, array{cents: int, gifts: int}>|null
     */
    private ?array $raised = null;

    /**
     * @return array<string, string>
     */
    public function getBreadcrumbs(): array
    {
        return [
            CampaignsAndFundsCluster::getUrl() => 'Campaigns & Funds',
            '#' => 'Giving Pages',
        ];
    }

    public function getSubheading(): ?string
    {
        return app(GivingPageService::class)->isAcceptingGifts()
            ? null
            : 'Online giving is not connected yet. A published page shows that it cannot take gifts until it is.';
    }

    public function raised(GivingPage $page): int
    {
        return $this->totals()[$page->id]['cents'] ?? 0;
    }

    public function giftCount(GivingPage $page): int
    {
        return $this->totals()[$page->id]['gifts'] ?? 0;
    }

    public function table(Table $table): Table
    {
        return parent::table($table)->recordActions([
            Action::make('share')
                ->icon(Heroicon::OutlinedLink)
                ->color('gray')
                ->visible(fn (GivingPage $record): bool => ! $record->isArchived())
                ->modalWidth(Width::TwoExtraLarge)
                ->modalHeading(fn (GivingPage $record): string => "Share {$record->title}")
                ->modalDescription(fn (GivingPage $record): ?string => $record->is_published ? null : 'This page is a draft. Publish it before sharing its address.')
                ->modalContent(fn (GivingPage $record, GivingPageService $pages): View => view('filament.app.giving-pages.share', [
                    'url' => $pages->url($record),
                    'snippet' => $pages->embedSnippet($record),
                ]))
                ->modalSubmitAction(false)
                ->modalCancelActionLabel('Done'),
            EditAction::make()
                ->modalWidth(Width::TwoExtraLarge)
                ->visible(fn (GivingPage $record): bool => ! $record->isArchived())
                ->mutateRecordDataUsing(fn (array $data, MoneyService $money): array => [
                    ...$data,
                    'preset_amounts' => array_map($money->toDecimal(...), $data['preset_amounts'] ?? []),
                ])
                ->using(fn (GivingPage $record, array $data, EditAction $action, ManageGivingPagesAction $pages): GivingPage => $this->attempt(
                    $action,
                    fn (): GivingPage => $pages->update($record, $this->toData($data)),
                )),
            Action::make('archive')
                ->authorize(Ability::ManageCampaignsAndFunds)
                ->icon(Heroicon::OutlinedArchiveBox)
                ->color('gray')
                ->visible(fn (GivingPage $record): bool => ! $record->isArchived())
                ->requiresConfirmation()
                ->modalDescription('The page stops answering at its address. Gifts made on it keep their history.')
                ->action(fn (GivingPage $record, ArchiveRecordAction $archive) => $archive->archive($record)),
            Action::make('restore')
                ->authorize(Ability::ManageCampaignsAndFunds)
                ->icon(Heroicon::OutlinedArrowUturnLeft)
                ->color('gray')
                ->visible(fn (GivingPage $record): bool => $record->isArchived())
                ->action(fn (GivingPage $record, ArchiveRecordAction $archive) => $archive->restore($record)),
        ]);
    }

    /**
     * @return list<Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->label('New giving page')
                ->icon(Heroicon::Plus)
                ->modalWidth(Width::TwoExtraLarge)
                ->createAnother(false)
                ->using(fn (array $data, CreateAction $action, ManageGivingPagesAction $pages): GivingPage => $this->attempt(
                    $action,
                    fn (): GivingPage => $pages->create($this->toData($data)),
                )),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function toData(array $data): GivingPageData
    {
        $isPublished = (bool) ($data['is_published'] ?? false);

        return new GivingPageData(
            title: (string) ($data['title'] ?? ''),
            slug: (string) ($data['slug'] ?? ''),
            intro: filled($data['intro'] ?? null) ? (string) $data['intro'] : null,
            fund: blank($data['fund_id'] ?? null) ? null : Fund::query()->whereKey($data['fund_id'])->firstOrFail(),
            campaign: blank($data['campaign_id'] ?? null) ? null : Campaign::query()->whereKey($data['campaign_id'])->firstOrFail(),
            presetAmounts: array_values(array_filter((array) ($data['preset_amounts'] ?? []), is_int(...))),
            allowRecurring: (bool) ($data['allow_recurring'] ?? false),
            allowFeeCoverage: (bool) ($data['allow_fee_coverage'] ?? false),
            isPublished: $isPublished,
            isDefault: $isPublished && (bool) ($data['is_default'] ?? false),
        );
    }

    /**
     * @return array<int, array{cents: int, gifts: int}>
     */
    private function totals(): array
    {
        return $this->raised ??= app(GivingPageService::class)->raisedByPage();
    }
}
