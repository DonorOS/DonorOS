<?php

declare(strict_types=1);

namespace App\Filament\Resources\GiftBatches\Pages;

use App\Actions\Gifts\ManageGiftBatchAction;
use App\Filament\Concerns\HasGiftsSubNavigation;
use App\Filament\Concerns\ReportsInvariantViolations;
use App\Filament\Resources\GiftBatches\GiftBatchResource;
use App\Filament\Resources\GiftBatches\Schemas\GiftBatchForm;
use App\Filament\Resources\GiftBatches\Schemas\GiftBatchFormState;
use App\Filament\Resources\Gifts\GiftResource;
use App\Models\User;
use App\Services\Organization\OrganizationSettingsService;
use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;

/**
 * Every batch, newest first. Opening one saves it at once and goes straight
 * to its entry workspace.
 */
final class ListGiftBatches extends ListRecords
{
    use HasGiftsSubNavigation;
    use ReportsInvariantViolations;

    protected static string $resource = GiftBatchResource::class;

    protected static ?string $title = 'Batches';

    /**
     * @return array<string, string>
     */
    public function getBreadcrumbs(): array
    {
        return [
            GiftResource::getUrl() => 'Gifts',
            '#' => 'Batches',
        ];
    }

    /**
     * @return list<Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('openBatch')
                ->label('New batch')
                ->icon(Heroicon::Plus)
                ->modalWidth(Width::TwoExtraLarge)
                ->modalHeading('New batch')
                ->modalDescription('The batch is saved as soon as you open it, and each gift is saved as you enter it.')
                ->modalSubmitActionLabel('Open batch')
                ->schema(GiftBatchForm::components())
                ->action(function (array $data, Action $action, ManageGiftBatchAction $batches, OrganizationSettingsService $settings): void {
                    $user = Auth::user();

                    $batch = $this->attempt($action, fn () => $batches->open(
                        GiftBatchFormState::toData($data, $settings->currency()),
                        $user instanceof User ? $user : null,
                    ));

                    $this->redirect(GiftBatchResource::getUrl('enter', ['record' => $batch]));
                }),
        ];
    }
}
