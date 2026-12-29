<?php

declare(strict_types=1);

namespace App\Filament\Resources\Gifts\Pages;

use App\Actions\Gifts\AdjustGiftAction;
use App\Actions\Gifts\DiscardDraftGiftAction;
use App\Actions\Gifts\PostGiftAction;
use App\Actions\Gifts\RecordGiftAction;
use App\Actions\Gifts\ReverseGiftAction;
use App\Actions\Gifts\UpdateGiftAttributionAction;
use App\Contracts\Extensions\ContributesToGift;
use App\Enums\LedgerStatus;
use App\Enums\ReversalReason;
use App\Filament\Concerns\ManagesReceipts;
use App\Filament\Extensions\ExtensionParts;
use App\Filament\Forms\MoneyInput;
use App\Filament\Resources\Gifts\GiftResource;
use App\Filament\Resources\Gifts\Schemas\GiftForm;
use App\Filament\Resources\Gifts\Schemas\GiftFormState;
use App\Models\Gift;
use App\Models\Receipt;
use App\Models\User;
use App\Services\Extensions\ExtensionRegistry;
use App\Services\Money\MoneyService;
use App\Services\Receipts\Data\ReceiptDocument;
use App\Services\Receipts\ReceiptDocumentService;
use App\Services\Receipts\ReceiptHistoryService;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\View as ViewComponent;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

/**
 * One ledger entry. A draft can be edited, posted, or discarded. A posted
 * gift is locked: its attribution can still be edited, and its accounting is
 * corrected by reversing or adjusting it, which adds entries.
 */
final class ViewGift extends ViewRecord
{
    use ManagesReceipts;

    protected static string $resource = GiftResource::class;

    protected string $view = 'filament.app.gifts.view';

    /**
     * Load what the page shows with the gift, not one row at a time.
     */
    protected function resolveRecord(int|string $key): Model
    {
        $gift = parent::resolveRecord($key);

        if (! $gift instanceof Gift) {
            return $gift;
        }

        $gift->load([
            'donor',
            'designations.fund',
            'designations.campaign',
            'softCredits.constituent',
            'tribute',
            'receipts',
            'reversals',
            'replacement',
            'batch',
        ]);

        // Each row takes its currency from the gift, which is already here.
        $gift->designations->each->setRelation('gift', $gift);
        $gift->softCredits->each->setRelation('gift', $gift);

        return $gift;
    }

    public function getTitle(): string
    {
        $gift = $this->gift();

        return app(MoneyService::class)->format($gift->amount_cents, $gift->currency).' from '.$gift->donor->display_name;
    }

    public function getSubheading(): string
    {
        $gift = $this->gift();

        return match ($gift->ledgerStatus()) {
            LedgerStatus::Draft => 'Draft. Not yet in the ledger.',
            LedgerStatus::Reversal => 'A reversal. It cannot be changed.',
            LedgerStatus::Reversed => 'Posted and reversed in full.',
            LedgerStatus::Posted, LedgerStatus::PartlyReversed => 'Posted. The amount, date, and funds are locked; correct them by reversing or adjusting.',
        };
    }

    /**
     * @return list<Action|ActionGroup>
     */
    protected function getHeaderActions(): array
    {
        return [
            $this->postAction(),
            $this->editDraftAction(),
            $this->discardAction(),
            $this->issueReceiptAction(),
            $this->editAttributionAction(),
            $this->adjustAction(),
            $this->reverseAction(),
            ActionGroup::make($this->extensionActions())->label('More')->button()->color('gray'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        return [
            'extensionSections' => app(ExtensionParts::class)->giftSections($this->gift()),
        ];
    }

    /**
     * The actions that enabled extensions add to the More menu, which is
     * shown only when one of them is.
     *
     * @return list<Action>
     */
    private function extensionActions(): array
    {
        $actions = [];

        $added = app(ExtensionRegistry::class)->gather(
            ContributesToGift::class,
            fn (ContributesToGift $extension): array => $extension->giftActions($this->gift()),
        );

        foreach ($added as $fromExtension) {
            array_push($actions, ...$fromExtension);
        }

        return $actions;
    }

    private function postAction(): Action
    {
        return Action::make('post')
            ->label('Post gift')
            ->visible(fn (): bool => ! $this->gift()->isPosted() && $this->gift()->batch_id === null)
            ->requiresConfirmation()
            ->modalHeading('Post this gift?')
            ->modalDescription('Once posted, the amount, date, donor, and funds can only be corrected by a reversal or an adjustment.')
            ->action(function (Action $action, PostGiftAction $postGift): void {
                $this->attempt($action, fn () => $postGift->handle($this->gift(), $this->user()));

                $this->finish('Gift posted', $this->gift());
            });
    }

    private function editDraftAction(): Action
    {
        return Action::make('editDraft')
            ->label('Edit draft')
            ->color('gray')
            ->visible(fn (): bool => ! $this->gift()->isPosted())
            ->slideOver()
            ->modalWidth(Width::TwoExtraLarge)
            ->modalHeading('Edit draft')
            ->modalSubmitActionLabel('Save draft')
            ->schema(GiftForm::components())
            ->fillForm(fn (): array => GiftFormState::fromGift($this->gift()))
            ->action(function (array $data, Action $action, RecordGiftAction $recordGift): void {
                $this->attempt($action, fn () => $recordGift->revise(
                    $this->gift(),
                    GiftFormState::toGiftData($data, $this->user(), asDraft: true),
                ));

                $this->finish('Draft saved', $this->gift());
            });
    }

    private function discardAction(): Action
    {
        return Action::make('discard')
            ->label('Discard')
            ->color('danger')
            ->outlined()
            ->visible(fn (): bool => ! $this->gift()->isPosted())
            ->requiresConfirmation()
            ->modalHeading('Discard this draft?')
            ->modalDescription('The draft was never posted, so it is deleted.')
            ->action(function (Action $action, DiscardDraftGiftAction $discard): void {
                $this->attempt($action, fn () => $discard->handle($this->gift()));

                Notification::make()->success()->title('Draft discarded')->send();

                $this->redirect(GiftResource::getUrl());
            });
    }

    private function editAttributionAction(): Action
    {
        return Action::make('editAttribution')
            ->label('Edit attribution')
            ->color('gray')
            ->visible(fn (): bool => $this->gift()->isPosted() && ! $this->gift()->isReversal())
            ->slideOver()
            ->modalWidth(Width::TwoExtraLarge)
            ->modalHeading('Edit attribution')
            ->modalDescription('Soft credits, the tribute, anonymity, and the memo do not change the ledger.')
            ->schema(GiftForm::attribution())
            ->fillForm(fn (): array => GiftFormState::attributionFromGift($this->gift()))
            ->action(function (array $data, Action $action, UpdateGiftAttributionAction $update): void {
                $this->attempt($action, fn () => $update->handle(
                    $this->gift(),
                    GiftFormState::softCredits($data),
                    GiftFormState::tribute($data),
                    filled($data['memo'] ?? null) ? (string) $data['memo'] : null,
                    (bool) ($data['is_anonymous'] ?? false),
                    $this->user(),
                ));

                $this->finish('Attribution updated', $this->gift());
            });
    }

    private function adjustAction(): Action
    {
        return Action::make('adjust')
            ->label('Adjust gift')
            ->color('gray')
            ->visible(fn (): bool => $this->canCorrect() && $this->gift()->replacement === null)
            ->slideOver()
            ->modalWidth(Width::TwoExtraLarge)
            ->modalHeading('Adjust gift')
            ->modalDescription('The posted gift is reversed and a corrected entry is recorded in its place. Both stay in the ledger.')
            ->modalSubmitActionLabel('Record correction')
            ->schema([
                ...GiftForm::accounting(),
                Textarea::make('adjustment_memo')
                    ->label('Reason for the correction')
                    ->required()
                    ->rows(2)
                    ->maxLength(2000),
            ])
            ->fillForm(fn (): array => GiftFormState::fromGift($this->gift()))
            ->action(function (array $data, Action $action, AdjustGiftAction $adjust): void {
                $replacement = $this->attempt($action, fn () => $adjust->handle(
                    $this->gift(),
                    GiftFormState::toAdjustment($data),
                    $this->user(),
                    (string) $data['adjustment_memo'],
                ));

                $this->finish('Gift adjusted', $replacement);
            });
    }

    private function reverseAction(): Action
    {
        return Action::make('reverse')
            ->label('Reverse gift')
            ->color('danger')
            ->outlined()
            ->visible(fn (): bool => $this->canCorrect())
            ->modalWidth(Width::Large)
            ->modalHeading('Reverse gift')
            ->modalDescription('A negative entry is recorded against this gift. The gift itself stays in the ledger.')
            ->modalSubmitActionLabel('Record reversal')
            ->schema([
                Select::make('reason')
                    ->options(ReversalReason::class)
                    ->required(),
                MoneyInput::make('amount')
                    ->label('Amount to reverse')
                    ->placeholder('All that still stands')
                    ->helperText(fn (): string => 'Leave blank to reverse '.app(MoneyService::class)->format($this->gift()->standingCents(), $this->gift()->currency).'.'),
                DatePicker::make('reversed_on')
                    ->label('Reversal date')
                    ->default(fn (): string => today()->toDateString())
                    ->required(),
                Textarea::make('memo')
                    ->rows(2)
                    ->maxLength(2000),
            ])
            ->action(function (array $data, Action $action, ReverseGiftAction $reverse): void {
                $reason = $data['reason'];

                $this->attempt($action, fn () => $reverse->handle(
                    $this->gift(),
                    $reason instanceof ReversalReason ? $reason : ReversalReason::from((string) $reason),
                    isset($data['amount']) ? (int) $data['amount'] : null,
                    (string) $data['reversed_on'],
                    filled($data['memo'] ?? null) ? (string) $data['memo'] : null,
                    reversedBy: $this->user(),
                ));

                $this->finish('Gift reversed', $this->gift());
            });
    }

    /**
     * Whether the gift is a posted gift with something left to reverse.
     */
    /**
     * The receipt as it will be issued, then the choice of how it goes out.
     */
    private function issueReceiptAction(): Action
    {
        return Action::make('issueReceipt')
            ->label('Preview and issue receipt')
            ->icon(Heroicon::OutlinedDocumentCheck)
            ->visible(fn (): bool => $this->canCorrect() && $this->gift()->receiptInForce() === null)
            ->modalWidth(Width::FourExtraLarge)
            ->modalHeading('Preview and issue receipt')
            ->modalDescription('This is the receipt as it will be issued. Once issued it takes a number and is kept exactly as shown.')
            ->modalSubmitActionLabel('Issue receipt')
            ->schema(fn (): array => [
                ViewComponent::make('filament.app.receipts.preview')
                    ->viewData(fn (): array => $this->receiptPreview(fn (): ReceiptDocument => app(ReceiptDocumentService::class)->forGift($this->gift()))),
                $this->deliveryField($this->gift()->donor),
            ])
            ->action(function (array $data, Action $action, ReceiptDocumentService $documents): void {
                $receipt = $this->attempt($action, fn () => $this->issueAndDeliver(
                    $documents->forGift($this->gift()),
                    (string) $data['delivery'],
                ));

                $this->notifyIssued($receipt);
                $this->receiptChanged();
            });
    }

    /**
     * @return Builder<Receipt>
     */
    protected function receiptsInScope(): Builder
    {
        return app(ReceiptHistoryService::class)->giftReceipts($this->gift());
    }

    protected function receiptChanged(): void
    {
        $this->redirect(GiftResource::getUrl('view', ['record' => $this->gift()]));
    }

    private function canCorrect(): bool
    {
        return in_array($this->gift()->ledgerStatus(), [LedgerStatus::Posted, LedgerStatus::PartlyReversed], true);
    }

    private function finish(string $message, Gift $gift): void
    {
        Notification::make()->success()->title(e($message))->send();

        $this->redirect(GiftResource::getUrl('view', ['record' => $gift]));
    }

    private function gift(): Gift
    {
        $gift = $this->getRecord();

        abort_unless($gift instanceof Gift, 404);

        return $gift;
    }

    private function user(): ?User
    {
        $user = Auth::user();

        return $user instanceof User ? $user : null;
    }
}
