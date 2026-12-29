<?php

declare(strict_types=1);

namespace App\Filament\Resources\GiftBatches\Pages;

use App\Actions\Constituents\CreateConstituentAction;
use App\Actions\Constituents\SyncPrimaryContactAction;
use App\Actions\Gifts\CloseGiftBatchAction;
use App\Actions\Gifts\DiscardDraftGiftAction;
use App\Actions\Gifts\ManageGiftBatchAction;
use App\Actions\Gifts\PostGiftBatchAction;
use App\Actions\Gifts\RecordGiftAction;
use App\Enums\Ability;
use App\Enums\ConstituentType;
use App\Enums\GiftBatchStatus;
use App\Enums\PaymentMethod;
use App\Exceptions\InvariantViolationException;
use App\Filament\Concerns\ReportsInvariantViolations;
use App\Filament\Pages\Receipts;
use App\Filament\Resources\Constituents\Schemas\ConstituentFormState;
use App\Filament\Resources\GiftBatches\GiftBatchResource;
use App\Filament\Resources\GiftBatches\Schemas\BatchEntryState;
use App\Filament\Resources\GiftBatches\Schemas\GiftBatchForm;
use App\Filament\Resources\GiftBatches\Schemas\GiftBatchFormState;
use App\Filament\Resources\Gifts\GiftResource;
use App\Filament\Resources\Gifts\Schemas\GiftForm;
use App\Filament\Resources\Gifts\Schemas\GiftFormState;
use App\Models\Campaign;
use App\Models\Constituent;
use App\Models\Fund;
use App\Models\Gift;
use App\Models\GiftBatch;
use App\Models\User;
use App\Services\Constituents\ConstituentLookupService;
use App\Services\Export\CsvExportService;
use App\Services\Gifts\Data\DepositLine;
use App\Services\Gifts\Data\DuplicateCheck;
use App\Services\Gifts\Data\GiftBatchSummary;
use App\Services\Gifts\DepositSummaryService;
use App\Services\Gifts\DuplicateCheckService;
use App\Services\Gifts\GiftBatchSummaryService;
use App\Services\Money\MoneyService;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\Checkbox;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Concerns\InteractsWithRecord;
use Filament\Resources\Pages\Page;
use Filament\Schemas\Components\View as ViewComponent;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The entry workspace of one batch.
 *
 * Nothing waits for a final save. The batch is a row from the moment it is
 * opened, and each gift becomes a draft row when Enter is pressed. The one
 * row still being typed lives in the browser, where the view keeps a copy
 * in local storage until it is saved. A reload, a crash, or an ended session
 * therefore loses nothing.
 *
 * The page holds the row and calls the actions. The figures in the
 * reconciliation bar come from `GiftBatchSummaryService`.
 */
final class EnterGiftBatch extends Page
{
    use InteractsWithRecord;
    use ReportsInvariantViolations;

    protected static string $resource = GiftBatchResource::class;

    protected string $view = 'filament.app.batches.entry';

    /**
     * The row being keyed. See `BatchEntryState`.
     *
     * @var array<string, mixed>
     */
    public array $entry = [];

    public string $donorSearch = '';

    /**
     * The quick-create form for a donor who is not on file yet, while it is open.
     *
     * @var array<string, mixed>|null
     */
    public ?array $newDonor = null;

    /**
     * The gift saved most recently, which the table highlights.
     */
    public ?int $savedGiftId = null;

    private ?GiftBatchSummary $summary = null;

    public function mount(int|string $record): void
    {
        $this->record = $this->resolveRecord($record);
        $this->entry = BatchEntryState::blank($this->batch());
    }

    public function getTitle(): string
    {
        return $this->batch()->name ?? "Batch {$this->batch()->id}";
    }

    /**
     * @return array<string, string>
     */
    public function getBreadcrumbs(): array
    {
        return [
            GiftResource::getUrl() => 'Gifts',
            GiftBatchResource::getUrl() => 'Batches',
            '#' => $this->getTitle(),
        ];
    }

    /**
     * Choose the donor of the row being keyed.
     */
    public function chooseDonor(int $constituentId): void
    {
        $donor = Constituent::query()->active()->whereKey($constituentId)->firstOrFail();

        $this->entry['donor_id'] = $donor->id;
        $this->donorSearch = '';
        $this->newDonor = null;
        $this->resetErrorBag('entry.donor_id');

        $this->dispatch('batch-focus', field: 'amount');
    }

    public function clearDonor(): void
    {
        $this->entry['donor_id'] = null;

        $this->dispatch('batch-focus', field: 'donor');
    }

    /**
     * Open the quick-create form, starting from what was typed in the search.
     */
    public function startNewDonor(): void
    {
        $typed = trim($this->donorSearch);
        $isEmail = str_contains($typed, '@');
        $words = $isEmail ? [] : (preg_split('/\s+/', $typed, -1, PREG_SPLIT_NO_EMPTY) ?: []);
        $lastName = count($words) > 1 ? array_pop($words) : null;

        $this->newDonor = [
            'type' => ConstituentType::Individual->value,
            'first_name' => implode(' ', $words),
            'last_name' => (string) $lastName,
            'organization_name' => $isEmail ? '' : $typed,
            'email' => $isEmail ? $typed : '',
        ];
    }

    public function cancelNewDonor(): void
    {
        $this->newDonor = null;
        $this->resetErrorBag();

        $this->dispatch('batch-focus', field: 'donor');
    }

    /**
     * Create the donor and choose them, without leaving the batch.
     *
     * Whoever may key a gift may add the donor it came from: a name and an
     * email address, and nothing more. That includes Finance, who cannot
     * otherwise change a person's record.
     */
    public function createDonor(CreateConstituentAction $create, SyncPrimaryContactAction $syncContact): void
    {
        Gate::authorize(Ability::ManageGifts);

        $isOrganization = ($this->newDonor['type'] ?? null) === ConstituentType::Organization->value;

        $this->validate([
            'newDonor.type' => ['required', 'in:individual,organization'],
            'newDonor.first_name' => ['nullable', 'string', 'max:255'],
            'newDonor.last_name' => $isOrganization ? ['nullable'] : ['required_without:newDonor.first_name', 'nullable', 'string', 'max:255'],
            'newDonor.organization_name' => $isOrganization ? ['required', 'string', 'max:255'] : ['nullable'],
            'newDonor.email' => ['nullable', 'email', 'max:255'],
        ], [
            'newDonor.last_name.required_without' => 'Enter a first or last name.',
            'newDonor.organization_name.required' => 'Enter the organization\'s name.',
            'newDonor.email.email' => 'Enter a valid email address.',
        ]);

        $state = $this->newDonor ?? [];
        $type = $isOrganization ? ConstituentType::Organization : ConstituentType::Individual;

        try {
            $donor = DB::transaction(function () use ($state, $type, $create, $syncContact): Constituent {
                $donor = $create->handle(ConstituentFormState::toData($state, $type));

                return $syncContact->handle($donor, filled($state['email'] ?? null) ? (string) $state['email'] : null);
            });
        } catch (InvariantViolationException $exception) {
            $this->refuse($exception);

            return;
        }

        $this->chooseDonor($donor->id);
    }

    /**
     * Save the row as a draft gift in the batch. This is what Enter does.
     *
     * A row that arrives a second time, because its first reply was lost on
     * the way back, is recognized by its token and is not saved again.
     */
    public function addGift(RecordGiftAction $recordGift, DuplicateCheckService $duplicates): void
    {
        $this->newDonor = null;

        $alreadySaved = $this->savedUnder($this->entry['token'] ?? null);

        if ($alreadySaved !== null) {
            $this->rowSaved($alreadySaved);

            return;
        }

        $entry = $this->validate(BatchEntryState::rules(), BatchEntryState::messages())['entry'];

        try {
            $gift = $recordGift->handle(BatchEntryState::toGiftData($entry, $this->batch(), $this->user()));
        } catch (InvariantViolationException $exception) {
            $this->refuse($exception);

            return;
        }

        $this->remember($this->entry['token'] ?? null, $gift);

        $duplicate = $duplicates->find($gift->donor_id, $gift->check_number, $this->batch(), exceptGiftId: $gift->id);

        if ($duplicate !== null) {
            Notification::make()
                ->warning()
                ->title('This check may have been entered twice')
                ->body(e($this->describe($duplicate).' Both are saved. Remove one if it is the same check.'))
                ->duration(12_000)
                ->send();
        }

        $this->rowSaved($gift);
    }

    /**
     * Start the next row with the fund, campaign, and date of the last one.
     */
    public function repeatLast(): void
    {
        $last = $this->batch()->gifts()->with('designations')->orderByDesc('id')->first();
        $designation = $last?->designations->first();

        if ($last === null || $designation === null) {
            return;
        }

        $this->entry['gift_date'] = $last->gift_date->toDateString();
        $this->entry['fund_id'] = $designation->fund_id;
        $this->entry['campaign_id'] = $designation->campaign_id;
    }

    /**
     * The whole gift form, for a row that needs a split, a soft credit, a
     * tribute, benefits, or a memo. It starts from what has been typed.
     */
    public function detailsAction(): Action
    {
        return Action::make('details')
            ->label('More details')
            ->link()
            ->size('sm')
            ->color('gray')
            ->slideOver()
            ->modalWidth(Width::TwoExtraLarge)
            ->modalHeading('Gift details')
            ->modalDescription('Split the gift, add a soft credit or a tribute, or record benefits received.')
            ->modalSubmitActionLabel('Save to batch')
            ->extraAttributes(['tabindex' => '-1'])
            ->schema(GiftForm::components())
            ->fillForm(fn (): array => BatchEntryState::toGiftForm($this->entry, $this->batch()))
            ->action(function (array $data, Action $action, RecordGiftAction $recordGift): void {
                $gift = $this->attempt($action, fn () => $recordGift->handle(
                    GiftFormState::toGiftData($data, $this->user())->with(batch: $this->batch(), currency: $this->batch()->currency),
                ));

                $this->rowSaved($gift);
            });
    }

    public function editRowAction(): Action
    {
        return Action::make('editRow')
            ->label('Edit')
            ->link()
            ->size('sm')
            ->color('gray')
            ->slideOver()
            ->modalWidth(Width::TwoExtraLarge)
            ->modalHeading('Edit gift')
            ->modalSubmitActionLabel('Save changes')
            ->schema(GiftForm::components())
            ->fillForm(fn (array $arguments): array => GiftFormState::fromGift($this->row($arguments)))
            ->action(function (array $data, array $arguments, Action $action, RecordGiftAction $recordGift): void {
                $gift = $this->attempt($action, fn () => $recordGift->revise(
                    $this->row($arguments),
                    GiftFormState::toGiftData($data, $this->user())->with(currency: $this->batch()->currency),
                ));

                $this->savedGiftId = $gift->id;
                $this->summary = null;

                Notification::make()->success()->title('Gift updated')->send();
            });
    }

    public function deleteRowAction(): Action
    {
        return Action::make('deleteRow')
            ->label('Remove')
            ->link()
            ->size('sm')
            ->color('gray')
            ->requiresConfirmation()
            ->modalHeading('Remove this gift from the batch?')
            ->modalDescription('It has not been posted, so it is deleted and leaves no entry in the ledger.')
            ->modalSubmitActionLabel('Remove gift')
            ->action(function (array $arguments, Action $action, DiscardDraftGiftAction $discard): void {
                $this->attempt($action, fn () => $discard->handle($this->row($arguments)));

                $this->summary = null;

                Notification::make()->success()->title('Gift removed')->send();
            });
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $batch = $this->batch()->loadMissing(['defaultFund', 'defaultCampaign', 'postedBy']);
        $donor = blank($this->entry['donor_id'] ?? null)
            ? null
            : Constituent::query()->active()->whereKey($this->entry['donor_id'])->first();
        $duplicate = $donor === null
            ? null
            : app(DuplicateCheckService::class)->find($donor->id, (string) ($this->entry['check_number'] ?? ''), $batch);

        return [
            'batch' => $batch,
            'summary' => $this->summary(),
            'rows' => $this->rows(),
            'funds' => Fund::query()->active()->orderBy('name')->pluck('name', 'id'),
            'campaigns' => Campaign::query()->active()->orderBy('name')->pluck('name', 'id'),
            'donor' => $donor,
            'matches' => $donor === null && $batch->isOpen()
                ? app(ConstituentLookupService::class)->search($this->donorSearch)
                : new Collection,
            'duplicateMessage' => $duplicate === null ? null : $this->describe($duplicate),
            'takesCheckNumber' => $batch->default_payment_method === PaymentMethod::Check,
            'money' => app(MoneyService::class),
        ];
    }

    /**
     * @return list<Action|ActionGroup>
     */
    protected function getHeaderActions(): array
    {
        return [
            $this->postAction(),
            $this->issueReceiptsAction(),
            $this->depositSummaryAction(),
            $this->exportAction(),
            $this->settingsAction(),
            ActionGroup::make([
                $this->closeAction(),
                $this->reopenAction(),
                $this->discardBatchAction(),
            ])->label('More')->button()->color('gray'),
        ];
    }

    private function postAction(): Action
    {
        return Action::make('post')
            ->label('Review and post')
            ->icon(Heroicon::OutlinedCheckBadge)
            ->visible(fn (): bool => ! $this->batch()->isPosted())
            ->modalWidth(Width::TwoExtraLarge)
            ->modalHeading('Post this batch')
            ->modalDescription('Posting adds every gift to the ledger at once. Posted gifts cannot be edited, only reversed or adjusted.')
            ->modalSubmitActionLabel('Post batch')
            ->schema(fn (): array => [
                ViewComponent::make('filament.app.batches.review')->viewData([
                    'summary' => $this->summary(),
                    'money' => app(MoneyService::class),
                ]),
                Checkbox::make('accept_variance')
                    ->label('Post with this difference from the control totals')
                    ->helperText('The control totals stay on the batch, so the difference remains on record.')
                    ->accepted()
                    ->validationMessages(['accepted' => 'Confirm the difference, or go back and correct the batch.'])
                    ->visible(fn (): bool => $this->summary()->hasVariance),
            ])
            ->action(function (array $data, Action $action, PostGiftBatchAction $post): void {
                $this->attempt($action, fn () => $post->handle(
                    $this->batch(),
                    $this->user(),
                    acceptVariance: (bool) ($data['accept_variance'] ?? false),
                ));

                Notification::make()->success()->title('Batch posted')->body('Every gift in it is now part of the ledger.')->send();

                $this->redirect(GiftBatchResource::getUrl('enter', ['record' => $this->batch()]));
            });
    }

    /**
     * Receipts for the batch are issued from the receipts hub, which opens
     * with this batch chosen.
     */
    private function issueReceiptsAction(): Action
    {
        return Action::make('issueReceipts')
            ->label('Issue receipts')
            ->icon(Heroicon::OutlinedEnvelope)
            ->visible(fn (): bool => $this->batch()->isPosted())
            ->url(fn (): string => Receipts::getUrl(['action' => 'issueBatch', 'actionArguments' => ['batch' => $this->batch()->id]]));
    }

    private function depositSummaryAction(): Action
    {
        return Action::make('depositSummary')
            ->label('Deposit summary')
            ->icon(Heroicon::OutlinedPrinter)
            ->color('gray')
            ->visible(fn (): bool => $this->summary()->count > 0)
            ->url(fn (): string => route('filament.app.gift-batches.deposit-summary', ['batch' => $this->batch()]));
    }

    private function exportAction(): Action
    {
        return Action::make('export')
            ->label('Export CSV')
            ->icon(Heroicon::OutlinedArrowDownTray)
            ->color('gray')
            ->visible(fn (): bool => $this->batch()->isPosted())
            ->action(function (DepositSummaryService $deposits, CsvExportService $csv, MoneyService $money): StreamedResponse {
                $deposit = $deposits->for($this->batch());

                return $csv->download(
                    "deposit-batch-{$deposit->batchId}.csv",
                    ['Check number', 'Received from', 'Payment method', 'Gift date', 'Fund', 'Amount'],
                    array_map(fn (DepositLine $line): array => [
                        $line->checkNumber,
                        $line->donorName,
                        $line->paymentMethod,
                        $line->giftDate,
                        $line->funds,
                        $money->toDecimal($line->amountCents),
                    ], $deposit->lines),
                );
            });
    }

    private function settingsAction(): Action
    {
        return Action::make('settings')
            ->label('Batch settings')
            ->icon(Heroicon::OutlinedAdjustmentsHorizontal)
            ->color('gray')
            ->visible(fn (): bool => $this->batch()->isOpen())
            ->modalWidth(Width::TwoExtraLarge)
            ->modalHeading('Batch settings')
            ->schema(GiftBatchForm::components())
            ->fillForm(fn (): array => GiftBatchFormState::fromBatch($this->batch()))
            ->action(function (array $data, Action $action, ManageGiftBatchAction $batches): void {
                $this->attempt($action, fn () => $batches->update(
                    $this->batch(),
                    GiftBatchFormState::toData($data, $this->batch()->currency),
                ));

                $this->reload('Batch settings saved');
            });
    }

    private function closeAction(): Action
    {
        return Action::make('close')
            ->label('Close for review')
            ->icon(Heroicon::OutlinedLockClosed)
            ->visible(fn (): bool => $this->batch()->isOpen())
            ->requiresConfirmation()
            ->modalHeading('Close this batch for review?')
            ->modalDescription('No gifts can be added or changed while it is closed. Someone else can then post it, or reopen it to make a correction.')
            ->modalSubmitActionLabel('Close batch')
            ->action(function (Action $action, CloseGiftBatchAction $close): void {
                $this->attempt($action, fn () => $close->handle($this->batch(), $this->user()));

                $this->reload('Batch closed');
            });
    }

    private function reopenAction(): Action
    {
        return Action::make('reopen')
            ->label('Reopen')
            ->icon(Heroicon::OutlinedLockOpen)
            ->visible(fn (): bool => $this->batch()->status === GiftBatchStatus::Closed)
            ->action(function (Action $action, ManageGiftBatchAction $batches): void {
                $this->attempt($action, fn () => $batches->reopen($this->batch()));

                $this->reload('Batch reopened');
            });
    }

    private function discardBatchAction(): Action
    {
        return Action::make('discardBatch')
            ->label('Discard batch')
            ->icon(Heroicon::OutlinedTrash)
            ->color('danger')
            ->visible(fn (): bool => $this->batch()->isOpen() && $this->summary()->count === 0)
            ->requiresConfirmation()
            ->modalHeading('Discard this empty batch?')
            ->modalSubmitActionLabel('Discard batch')
            ->action(function (Action $action, ManageGiftBatchAction $batches): void {
                $this->attempt($action, fn () => $batches->discard($this->batch()));

                Notification::make()->success()->title('Batch discarded')->send();

                $this->redirect(GiftBatchResource::getUrl());
            });
    }

    /**
     * Clear the row for the next check and tell the view what was saved.
     */
    private function rowSaved(Gift $gift): void
    {
        $this->savedGiftId = $gift->id;
        $this->summary = null;
        $this->donorSearch = '';
        $this->entry = BatchEntryState::blank($this->batch());

        $this->dispatch('batch-row-saved');
    }

    /**
     * The gift a row's token has already been saved as, if it has been.
     */
    private function savedUnder(mixed $token): ?Gift
    {
        if (! is_string($token) || $token === '') {
            return null;
        }

        $giftId = Cache::get($this->tokenKey($token));

        return $giftId === null
            ? null
            : Gift::query()->where('batch_id', $this->batch()->id)->whereKey($giftId)->first();
    }

    private function remember(mixed $token, Gift $gift): void
    {
        if (is_string($token) && $token !== '') {
            Cache::put($this->tokenKey($token), $gift->id, now()->addDay());
        }
    }

    private function tokenKey(string $token): string
    {
        return "gift-batch:{$this->batch()->id}:row:".hash('xxh128', $token);
    }

    /**
     * What an earlier gift with the same donor and check number looks like,
     * in words.
     */
    private function describe(DuplicateCheck $duplicate): string
    {
        $amount = app(MoneyService::class)->format($duplicate->amountCents, $duplicate->currency);
        $where = $duplicate->inSameBatch ? 'is already in this batch' : 'was already recorded';

        return "Check {$duplicate->checkNumber} from this donor {$where}: {$amount} on {$duplicate->giftDate->format('M j, Y')}.";
    }

    private function reload(string $message): void
    {
        Notification::make()->success()->title(e($message))->send();

        $this->redirect(GiftBatchResource::getUrl('enter', ['record' => $this->batch()]));
    }

    private function summary(): GiftBatchSummary
    {
        return $this->summary ??= app(GiftBatchSummaryService::class)->for($this->batch());
    }

    /**
     * The batch's gifts, the most recent entry first.
     *
     * @return Collection<int, Gift>
     */
    private function rows(): Collection
    {
        return $this->batch()->gifts()
            ->with(['donor', 'designations.fund', 'designations.campaign', 'softCredits', 'tribute'])
            ->orderByDesc('id')
            ->get()
            ->toBase();
    }

    /**
     * The draft gift a row action was called for. It must be in this batch.
     *
     * @param  array<string, mixed>  $arguments
     */
    private function row(array $arguments): Gift
    {
        return Gift::query()
            ->where('batch_id', $this->batch()->id)
            ->whereKey($arguments['gift'] ?? null)
            ->firstOrFail();
    }

    private function batch(): GiftBatch
    {
        $batch = $this->getRecord();

        abort_unless($batch instanceof GiftBatch, 404);

        return $batch;
    }

    private function user(): ?User
    {
        $user = Auth::user();

        return $user instanceof User ? $user : null;
    }
}
