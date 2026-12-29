<?php

declare(strict_types=1);

namespace DonorOS\MatchingGifts\Filament\Concerns;

use App\Enums\Ability;
use App\Enums\PaymentMethod;
use App\Filament\Concerns\ReportsInvariantViolations;
use App\Filament\Forms\MoneyInput;
use App\Filament\Tables\MoneyColumn;
use App\Models\Fund;
use App\Models\User;
use App\Services\Extensions\RecordLinks;
use App\Services\Money\MoneyService;
use DonorOS\MatchingGifts\Actions\CloseMatchAction;
use DonorOS\MatchingGifts\Actions\Data\MatchReceipt;
use DonorOS\MatchingGifts\Actions\MarkMatchSubmittedAction;
use DonorOS\MatchingGifts\Actions\RecordMatchReceivedAction;
use DonorOS\MatchingGifts\Enums\MatchStatus;
use DonorOS\MatchingGifts\MatchingGiftsExtension;
use DonorOS\MatchingGifts\Models\GiftMatch;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Enums\Width;
use Filament\Tables\Columns\Column;
use Filament\Tables\Columns\TextColumn;
use Illuminate\Support\Facades\Auth;

/**
 * The table of matches, as the gift's page and the view under Views &
 * Reports both show it: what each row says, and what a person may do with
 * it. Every change goes through an action of the extension.
 */
trait ManagesMatches
{
    use ReportsInvariantViolations;

    /**
     * @param  bool  $withGift  Whether to say whose gift each match is of. A gift's own page already does.
     * @return list<Column>
     */
    protected function matchColumns(bool $withGift): array
    {
        return [
            ...$withGift ? [
                TextColumn::make('gift.donor.display_name')
                    ->label('Donor')
                    ->weight('medium')
                    ->url(fn (GiftMatch $record): ?string => RecordLinks::constituent($record->gift->donor_id)),
                TextColumn::make('gift.gift_date')
                    ->label('Their gift')
                    ->state(fn (GiftMatch $record): string => app(MoneyService::class)->format($record->gift->amount_cents, $record->gift->currency))
                    ->description(fn (GiftMatch $record): string => $record->gift->gift_date->format('M j, Y'))
                    ->url(fn (GiftMatch $record): ?string => RecordLinks::gift($record->gift_id)),
            ] : [],
            TextColumn::make('employer.display_name')
                ->label('Employer')
                ->placeholder('No longer on file')
                ->url(fn (GiftMatch $record): ?string => $record->employer === null ? null : RecordLinks::constituent($record->employer->id)),
            MoneyColumn::make('amount_cents')
                ->label('Expected'),
            TextColumn::make('status')
                ->badge()
                ->wrap()
                ->description(fn (GiftMatch $record): ?string => match ($record->status) {
                    MatchStatus::Expected => null,
                    MatchStatus::Submitted => $record->submitted_on?->format('M j, Y'),
                    MatchStatus::Received => $record->receivedGift === null
                        ? $record->received_on?->format('M j, Y')
                        : app(MoneyService::class)->format($record->receivedGift->amount_cents, $record->receivedGift->currency).' on '.$record->received_on?->format('M j, Y'),
                    MatchStatus::NotComing => $record->closed_reason,
                })
                ->url(fn (GiftMatch $record): ?string => $record->received_gift_id === null ? null : RecordLinks::gift($record->received_gift_id)),
        ];
    }

    /**
     * What a person may do with a match, by name.
     *
     * @return array{submitted: Action, received: Action, notComing: Action}
     */
    protected function matchActions(): array
    {
        return [
            'submitted' => Action::make('submitted')
                ->label('Mark submitted')
                ->color('gray')
                ->authorize(MatchingGiftsExtension::TRACK)
                ->visible(fn (GiftMatch $record): bool => $record->status === MatchStatus::Expected)
                ->modalWidth(Width::Medium)
                ->modalHeading('Mark the match submitted')
                ->modalSubmitActionLabel('Mark submitted')
                ->schema([
                    DatePicker::make('submitted_on')
                        ->label('Sent to the employer on')
                        ->default(fn (): string => today()->toDateString())
                        ->maxDate(fn (): string => today()->toDateString())
                        ->required(),
                ])
                ->action(function (GiftMatch $record, array $data, Action $action, MarkMatchSubmittedAction $submit): void {
                    $this->attempt($action, fn (): GiftMatch => $submit->handle($record, (string) $data['submitted_on']));

                    Notification::make()->success()->title('Match marked submitted')->send();
                }),

            'received' => Action::make('received')
                ->label('Record the match')
                ->authorize([MatchingGiftsExtension::TRACK, Ability::ManageGifts])
                ->visible(fn (GiftMatch $record): bool => $record->status->isOpen() && $record->employer !== null)
                ->modalWidth(Width::Large)
                ->modalHeading(fn (GiftMatch $record): string => "Record the match from {$record->employer?->display_name}")
                ->modalDescription('This records the employer\'s gift in the ledger, with a soft credit to the donor whose gift it matches. Once posted, it is corrected only by a reversal or an adjustment.')
                ->modalSubmitActionLabel('Record the gift')
                ->fillForm(fn (GiftMatch $record): array => [
                    'amount' => $record->amount_cents,
                    'received_on' => today()->toDateString(),
                    'payment_method' => PaymentMethod::Check->value,
                    'fund_id' => $record->gift->designations->first()?->fund_id,
                ])
                ->schema([
                    MoneyInput::make('amount')
                        ->label('Amount received')
                        ->required(),
                    DatePicker::make('received_on')
                        ->label('Received on')
                        ->maxDate(fn (): string => today()->toDateString())
                        ->required(),
                    Select::make('payment_method')
                        ->options([
                            PaymentMethod::Check->value => PaymentMethod::Check->getLabel(),
                            PaymentMethod::Ach->value => PaymentMethod::Ach->getLabel(),
                            PaymentMethod::Other->value => PaymentMethod::Other->getLabel(),
                        ])
                        ->live()
                        ->required(),
                    TextInput::make('check_number')
                        ->label('Check number')
                        ->maxLength(50)
                        ->visible(fn (Get $get): bool => $get('payment_method') === PaymentMethod::Check->value),
                    Select::make('fund_id')
                        ->label('Fund')
                        ->options(fn (): array => Fund::query()->active()->orderBy('name')->pluck('name', 'id')->all())
                        ->searchable()
                        ->required(),
                ])
                ->action(function (GiftMatch $record, array $data, Action $action, RecordMatchReceivedAction $receive): void {
                    $user = Auth::user();

                    $this->attempt($action, fn (): GiftMatch => $receive->handle($record, new MatchReceipt(
                        amountCents: (int) $data['amount'],
                        receivedOn: (string) $data['received_on'],
                        paymentMethod: PaymentMethod::from((string) $data['payment_method']),
                        fund: Fund::query()->active()->findOrFail((int) $data['fund_id']),
                        checkNumber: filled($data['check_number'] ?? null) ? (string) $data['check_number'] : null,
                        recordedBy: $user instanceof User ? $user : null,
                    )));

                    Notification::make()->success()->title('The employer\'s gift is recorded')->send();
                }),

            'notComing' => Action::make('notComing')
                ->label('Not coming')
                ->color('gray')
                ->authorize(MatchingGiftsExtension::TRACK)
                ->visible(fn (GiftMatch $record): bool => $record->status->isOpen())
                ->modalWidth(Width::Medium)
                ->modalHeading('Mark the match as not coming')
                ->modalDescription('The match stays on file with the reason, and is no longer awaited.')
                ->modalSubmitActionLabel('Mark as not coming')
                ->schema([
                    TextInput::make('reason')
                        ->label('Why')
                        ->placeholder('The employer matches up to a yearly limit, which was reached.')
                        ->maxLength(CloseMatchAction::REASON_LENGTH)
                        ->required(),
                ])
                ->action(function (GiftMatch $record, array $data, Action $action, CloseMatchAction $close): void {
                    $this->attempt($action, fn (): GiftMatch => $close->handle($record, (string) $data['reason']));

                    Notification::make()->success()->title('Match marked as not coming')->send();
                }),
        ];
    }
}
