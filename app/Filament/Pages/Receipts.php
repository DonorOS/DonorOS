<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Actions\Receipts\StartReceiptRunAction;
use App\Enums\Ability;
use App\Enums\HouseholdRole;
use App\Enums\ReceiptRunType;
use App\Filament\Concerns\HasGiftsSubNavigation;
use App\Filament\Concerns\ReportsInvariantViolations;
use App\Filament\Concerns\RequiresAbility;
use App\Filament\Resources\Constituents\ConstituentResource;
use App\Filament\Resources\Gifts\GiftResource;
use App\Livewire\ReceiptsWaiting;
use App\Models\GiftBatch;
use App\Models\Receipt;
use App\Models\ReceiptRun;
use App\Models\User;
use App\Services\Organization\OrganizationSettingsService;
use App\Services\Receipts\Data\ReceiptPreflight;
use App\Services\Receipts\ReceiptDeliveryService;
use App\Services\Receipts\ReceiptPreflightService;
use App\Services\Receipts\ReceiptRunService;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\View as ViewComponent;
use Filament\Support\Enums\Width;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Locked;

/**
 * Receipts and year-end statements in bulk: for a posted batch, for every
 * gift still waiting, or for a whole tax year.
 *
 * Each run starts with a count of who can be emailed, who needs a printed
 * copy, and who cannot be sent a receipt yet. The run itself is worked
 * through on the queue, and this page follows it.
 */
final class Receipts extends Page
{
    use HasGiftsSubNavigation;
    use ReportsInvariantViolations;
    use RequiresAbility;

    protected static ?string $title = 'Receipts';

    protected static ?string $slug = 'receipts';

    protected static bool $shouldRegisterNavigation = false;

    protected string $view = 'filament.app.receipts.hub';

    /**
     * Whether a run was waiting or under way when the page was last drawn.
     */
    #[Locked]
    public bool $runWasPending = false;

    protected static function ability(): Ability
    {
        return Ability::ManageGifts;
    }

    /**
     * @return array<string, string>
     */
    public function getBreadcrumbs(): array
    {
        return [
            GiftResource::getUrl() => 'Gifts',
            '#' => 'Receipts',
        ];
    }

    public function issueUnacknowledgedAction(): Action
    {
        return $this->startAction('issueUnacknowledged', ReceiptRunType::Unacknowledged)
            ->label('Review and issue')
            ->modalHeading('Receipts for unacknowledged gifts')
            ->modalDescription('One receipt for each posted gift that does not have one.')
            ->schema(fn (): array => [
                $this->preflightView(fn (): ReceiptPreflight => app(ReceiptPreflightService::class)->previewForUnacknowledged()),
            ]);
    }

    public function issueBatchAction(): Action
    {
        return $this->startAction('issueBatch', ReceiptRunType::Batch)
            ->label('Choose a batch')
            ->modalHeading('Receipts for a posted batch')
            ->modalDescription('One receipt for each gift in the batch that does not have one.')
            ->fillForm(fn (array $arguments): array => ['batch' => $arguments['batch'] ?? null])
            ->schema(fn (): array => [
                Select::make('batch')
                    ->label('Batch')
                    ->options(app(ReceiptRunService::class)->batchesAwaitingReceipts())
                    ->placeholder('Choose a posted batch')
                    ->live()
                    ->required(),
                $this->preflightView(fn (Get $get): ?ReceiptPreflight => ($batch = $this->batch($get('batch'))) === null
                    ? null
                    : app(ReceiptPreflightService::class)->previewForBatch($batch)),
            ]);
    }

    public function issueStatementsAction(): Action
    {
        return $this->startAction('issueStatements', ReceiptRunType::AnnualStatements)
            ->label('Choose a year')
            ->modalHeading('Year-end giving statements')
            ->modalDescription('One statement for each donor with giving in the calendar year. A household of two or more gets one joint statement.')
            ->schema(fn (): array => [
                Select::make('year')
                    ->label('Tax year')
                    ->options(app(ReceiptRunService::class)->statementYears())
                    ->default((int) now()->year - 1)
                    ->selectablePlaceholder(false)
                    ->live()
                    ->required(),
                $this->preflightView(fn (Get $get): ?ReceiptPreflight => blank($get('year'))
                    ? null
                    : app(ReceiptPreflightService::class)->previewForYear((int) $get('year'))),
            ]);
    }

    /**
     * Who a run held back, and why.
     */
    public function exceptionsAction(): Action
    {
        return Action::make('exceptions')
            ->label('See who was held back')
            ->link()
            ->size('sm')
            ->modalWidth(Width::TwoExtraLarge)
            ->modalHeading('Held back from this run')
            ->modalDescription('No receipt was issued for these. Correct what is missing and start a new run: it issues only what is still waiting.')
            ->modalContent(fn (array $arguments) => view('filament.app.receipts.exceptions', [
                'exceptions' => ReceiptRun::query()->whereKey($arguments['run'] ?? null)->firstOrFail()->exceptions,
            ]))
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Close');
    }

    /**
     * The receipts that could not be emailed lately, each with a link to
     * the page it can be sent again from.
     */
    public function notEmailedAction(): Action
    {
        return Action::make('notEmailed')
            ->label('See which')
            ->color('gray')
            ->modalWidth(Width::TwoExtraLarge)
            ->modalHeading('Receipts that could not be emailed')
            ->modalDescription('Each was issued, and its email was not accepted by the mail provider. Open the donor to send it again, or download its PDF to print and mail.')
            ->modalContent(function (ReceiptRunService $runs) {
                $receipts = $runs->notEmailedReceipts();

                return view('filament.app.receipts.not-emailed', [
                    'receipts' => $receipts->map(fn (Receipt $receipt): array => [
                        'number' => $receipt->formattedNumber(),
                        'name' => $receipt->recipient_name,
                        'failedOn' => $receipt->email_failed_at?->format('M j, Y'),
                        'url' => self::donorUrl($receipt),
                        'pdf' => route('filament.app.receipts.pdf', ['receipt' => $receipt]),
                    ])->all(),
                    'more' => max(0, $runs->notEmailedCount() - $receipts->count()),
                ]);
            })
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Close');
    }

    /**
     * What is waiting for a receipt is counted apart from the page, by
     * `ReceiptsWaiting`, which is told to count again when a run starts and
     * when the last one under way has ended. The page is drawn every few
     * seconds while a run is worked through or an email is waiting. It
     * counts only the receipts whose email is waiting or could not be sent,
     * each through an index that holds no other receipt.
     *
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $runs = app(ReceiptRunService::class);
        $hasPending = $runs->hasPending();
        $waitingToBeEmailed = $runs->waitingToBeEmailedCount();

        if ($this->runWasPending && ! $hasPending) {
            $this->dispatch(ReceiptsWaiting::COUNT_AGAIN);
        }

        $this->runWasPending = $hasPending;

        return [
            'ready' => app(OrganizationSettingsService::class)->current()->isReadyForReceipts(),
            'runs' => $runs->recent(),
            'hasPending' => $hasPending,
            'waitingToBeEmailed' => $waitingToBeEmailed,
            'notEmailed' => $runs->notEmailedCount(),
            'notEmailedDays' => ReceiptRunService::NOT_EMAILED_SHOWN_DAYS,
        ];
    }

    /**
     * An action that shows what a run would do and, once confirmed, starts it.
     */
    private function startAction(string $name, ReceiptRunType $type): Action
    {
        return Action::make($name)
            ->color('gray')
            ->modalWidth(Width::TwoExtraLarge)
            ->modalSubmitActionLabel('Start issuing')
            ->action(function (array $data, Action $action, StartReceiptRunAction $start) use ($type): void {
                $user = Auth::user();

                $this->attempt($action, fn () => $start->handle(
                    $type,
                    $this->batch($data['batch'] ?? null),
                    blank($data['year'] ?? null) ? null : (int) $data['year'],
                    $user instanceof User ? $user : null,
                ));

                $this->dispatch(ReceiptsWaiting::COUNT_AGAIN);

                Notification::make()
                    ->success()
                    ->title('Receipts are being issued')
                    ->body('You can leave this page. The run carries on, and its progress is kept here.')
                    ->send();
            });
    }

    /**
     * The page a receipt can be sent again from: its donor's, or for a
     * joint statement that of the member the household is written to.
     */
    private static function donorUrl(Receipt $receipt): ?string
    {
        $members = $receipt->household?->members;
        $donor = $receipt->constituent_id
            ?? $members?->firstWhere('household_role', HouseholdRole::Primary)?->id
            ?? $members?->sortBy('id')->first()?->id;

        return $donor === null ? null : ConstituentResource::profileUrl($donor);
    }

    private function batch(mixed $id): ?GiftBatch
    {
        return blank($id) ? null : GiftBatch::query()->whereKey($id)->first();
    }

    /**
     * @param  callable(Get): (ReceiptPreflight|null)  $preflight
     */
    private function preflightView(callable $preflight): ViewComponent
    {
        return ViewComponent::make('filament.app.receipts.preflight')->viewData(fn (Get $get): array => [
            'preflight' => $preflight($get),
            'offersEmail' => app(ReceiptDeliveryService::class)->offersEmail(),
            'ready' => app(OrganizationSettingsService::class)->current()->isReadyForReceipts(),
        ]);
    }
}
