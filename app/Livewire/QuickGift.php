<?php

declare(strict_types=1);

namespace App\Livewire;

use App\Actions\Gifts\RecordGiftAction;
use App\Enums\Ability;
use App\Filament\Concerns\ReportsInvariantViolations;
use App\Filament\Resources\Gifts\GiftResource;
use App\Filament\Resources\Gifts\Schemas\GiftForm;
use App\Filament\Resources\Gifts\Schemas\GiftFormState;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Notifications\Notification;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Livewire\Component;

/**
 * The Quick Gift button in the top bar. It opens a slide-over on any page
 * and records the gift through `RecordGiftAction`.
 */
final class QuickGift extends Component implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;
    use ReportsInvariantViolations;

    public function quickGiftAction(): Action
    {
        return Action::make('quickGift')
            ->authorize(Ability::ManageGifts)
            ->label('Quick Gift')
            ->icon(Heroicon::Plus)
            ->size('sm')
            ->slideOver()
            ->modalWidth(Width::TwoExtraLarge)
            ->modalHeading('Quick Gift')
            ->modalDescription('Record a gift and post it to the ledger.')
            ->modalSubmitActionLabel('Record gift')
            ->schema(GiftForm::components())
            ->extraModalFooterActions(fn (Action $action): array => [
                $action->makeModalSubmitAction('saveDraft', arguments: ['draft' => true])
                    ->label('Save as draft')
                    ->color('gray'),
            ])
            ->action(function (array $data, array $arguments, Action $action, RecordGiftAction $recordGift): void {
                $asDraft = (bool) ($arguments['draft'] ?? false);
                $user = Auth::user();

                $gift = $this->attempt($action, fn () => $recordGift->handle(
                    GiftFormState::toGiftData($data, $user instanceof User ? $user : null, $asDraft),
                ));

                Notification::make()
                    ->success()
                    ->title(e($asDraft ? 'Draft saved' : 'Gift recorded'))
                    ->actions([
                        Action::make('view')
                            ->label('View gift')
                            ->url(GiftResource::getUrl('view', ['record' => $gift])),
                    ])
                    ->send();

                $this->dispatch('gift-recorded');
            });
    }

    public function render(): View
    {
        return view('livewire.quick-gift');
    }
}
