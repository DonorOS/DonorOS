<?php

declare(strict_types=1);

namespace App\Filament\Concerns;

use App\Actions\Receipts\IssueReceiptAction;
use App\Actions\Receipts\ReissueReceiptAction;
use App\Actions\Receipts\SendReceiptAction;
use App\Actions\Receipts\VoidReceiptAction;
use App\Enums\Ability;
use App\Enums\DeliveryMethod;
use App\Enums\ReceiptChannel;
use App\Exceptions\InvariantViolationException;
use App\Models\Constituent;
use App\Models\Household;
use App\Models\Receipt;
use App\Models\User;
use App\Services\Organization\OrganizationSettingsService;
use App\Services\Receipts\Data\ReceiptDocument;
use App\Services\Receipts\ReceiptDeliveryService;
use App\Services\Receipts\ReceiptRenderService;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Enums\Width;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Receipts on a page that shows them: preview, issue, resend, and void or
 * reissue. The page says which receipts are its own, and every action looks
 * a receipt up within those.
 *
 * @phpstan-require-extends Page
 */
trait ManagesReceipts
{
    use ReportsInvariantViolations;

    /**
     * The receipts this page may act on.
     *
     * @return Builder<Receipt>
     */
    abstract protected function receiptsInScope(): Builder;

    /**
     * Show the page again after a receipt was issued, sent, or voided.
     */
    abstract protected function receiptChanged(): void;

    public function resendReceiptAction(): Action
    {
        return Action::make('resendReceipt')
            ->authorize(Ability::ManageGifts)
            ->visible(fn (ReceiptDeliveryService $delivery): bool => $delivery->offersEmail())
            ->label('Resend email')
            ->link()
            ->size('sm')
            ->requiresConfirmation()
            ->modalHeading('Email this receipt again?')
            ->modalDescription('The PDF of the receipt as it was issued is sent to the primary email address on file.')
            ->modalSubmitActionLabel('Send email')
            ->action(function (array $arguments, Action $action, SendReceiptAction $send): void {
                $receipt = $this->attempt($action, fn () => $send->handle($this->receiptInScope($arguments)))->refresh();

                match (true) {
                    $receipt->couldNotBeEmailed() => Notification::make()->warning()->title('Receipt could not be emailed')->body(e(self::emailStanding($receipt)))->send(),
                    $receipt->isWaitingToBeEmailed() => Notification::make()->success()->title('Receipt on its way')->body(e(self::emailStanding($receipt)))->send(),
                    default => Notification::make()->success()->title('Receipt emailed')->body(e(self::emailStanding($receipt)))->send(),
                };

                $this->receiptChanged();
            });
    }

    public function voidReceiptAction(): Action
    {
        return Action::make('voidReceipt')
            ->authorize(Ability::ManageGifts)
            ->label('Void or reissue')
            ->link()
            ->size('sm')
            ->color('gray')
            ->modalWidth(Width::Large)
            ->modalHeading('Void this receipt')
            ->modalDescription('The receipt stays on record, marked void with your reason. A corrected receipt takes a new number and names the one it replaces.')
            ->modalSubmitActionLabel('Void receipt')
            ->schema([
                Textarea::make('reason')
                    ->label('Reason')
                    ->rows(2)
                    ->required()
                    ->maxLength(255),
                Toggle::make('reissue')
                    ->label('Issue a corrected receipt in its place')
                    ->helperText('Drawn from the gifts, the donor, and the organization as they are now.')
                    ->default(true),
            ])
            ->action(function (array $data, array $arguments, Action $action, VoidReceiptAction $void, ReissueReceiptAction $reissue): void {
                $receipt = $this->receiptInScope($arguments);

                if ($data['reissue'] ?? false) {
                    $replacement = $this->attempt($action, fn () => $reissue->handle($receipt, (string) $data['reason'], issuedBy: $this->receiptUser()));

                    Notification::make()
                        ->success()
                        ->title(e("Receipt {$replacement->formattedNumber()} issued"))
                        ->body(e("It replaces {$receipt->formattedNumber()}, which is now void."))
                        ->send();
                } else {
                    $this->attempt($action, fn () => $void->handle($receipt, (string) $data['reason']));

                    Notification::make()->success()->title(e("Receipt {$receipt->formattedNumber()} voided"))->send();
                }

                $this->receiptChanged();
            });
    }

    /**
     * What the preview shows: the document as it would be issued now, or
     * the reason there is nothing to issue.
     *
     * @param  Closure(): ReceiptDocument  $document
     * @return array{html: string|null, ready: bool, problem: string|null}
     */
    protected function receiptPreview(Closure $document): array
    {
        $organization = app(OrganizationSettingsService::class)->current();
        $ready = $organization->isReadyForReceipts();

        try {
            $drawn = $document();
        } catch (InvariantViolationException $exception) {
            return ['html' => null, 'ready' => $ready, 'problem' => $exception->getMessage()];
        }

        if ($drawn->giftIds === []) {
            return ['html' => null, 'ready' => $ready, 'problem' => 'There are no gifts to receipt for this period.'];
        }

        $renderer = app(ReceiptRenderService::class);

        return ['html' => $renderer->html($renderer->snapshot($drawn, $organization)), 'ready' => $ready, 'problem' => null];
    }

    /**
     * The choice of how a receipt goes out. Email is offered only to
     * someone who has an address and may be emailed, and only once the
     * installation sends email.
     */
    protected function deliveryField(Constituent|Household $recipient): Radio
    {
        $plan = app(ReceiptDeliveryService::class)->planFor($recipient);
        $canEmail = $plan->channel === ReceiptChannel::Email && $plan->email !== null;

        return Radio::make('delivery')
            ->label('How it goes out')
            ->options(array_filter([
                'email' => $canEmail ? "Issue and email to {$plan->email}" : null,
                'print' => 'Issue to print and mail',
            ]))
            ->default($canEmail ? 'email' : 'print')
            ->helperText($canEmail ? null : "Email is not offered: {$plan->reason}")
            ->required();
    }

    /**
     * Issue the receipt and, when asked, email it. Both happen or neither.
     *
     * @throws InvariantViolationException
     */
    protected function issueAndDeliver(ReceiptDocument $document, string $delivery): Receipt
    {
        return DB::transaction(function () use ($document, $delivery): Receipt {
            $receipt = app(IssueReceiptAction::class)->handle(
                $document,
                $delivery === 'email' ? DeliveryMethod::Email : DeliveryMethod::PdfPrint,
                $this->receiptUser(),
            );

            return $delivery === 'email' ? app(SendReceiptAction::class)->handle($receipt) : $receipt;
        });
    }

    protected function notifyIssued(Receipt $receipt): void
    {
        $receipt->refresh();

        Notification::make()
            ->success()
            ->title(e("Receipt {$receipt->formattedNumber()} issued"))
            ->body(e(self::emailStanding($receipt) ?? 'Download the PDF to print and mail.'))
            ->actions([
                Action::make('download')
                    ->label('Download PDF')
                    ->button()
                    ->url(route('filament.app.receipts.pdf', ['receipt' => $receipt])),
            ])
            ->send();
    }

    /**
     * What to tell someone of a receipt's email, from what the receipt
     * records now: that the mail provider has taken it, that it is waiting,
     * or that it could not be sent. Null for a receipt nobody has asked to
     * email.
     */
    private static function emailStanding(Receipt $receipt): ?string
    {
        return match (true) {
            $receipt->couldNotBeEmailed() => 'It could not be emailed. Whoever looks after your server can find the reason in its log. You can send it again, or download the PDF to print and mail.',
            $receipt->isWaitingToBeEmailed() => 'It is waiting to be emailed. Its line on this page says when it has gone.',
            $receipt->emailed_to !== null => "Emailed to {$receipt->emailed_to}.",
            default => null,
        };
    }

    /**
     * The receipt an action was called for. It must be one of this page's.
     *
     * @param  array<string, mixed>  $arguments
     */
    protected function receiptInScope(array $arguments): Receipt
    {
        return $this->receiptsInScope()->whereKey($arguments['receipt'] ?? null)->firstOrFail();
    }

    private function receiptUser(): ?User
    {
        $user = Auth::user();

        return $user instanceof User ? $user : null;
    }
}
