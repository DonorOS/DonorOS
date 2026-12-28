<?php

declare(strict_types=1);

namespace App\Filament\Resources\Constituents\Pages;

use App\Actions\Addresses\ManageAddressesAction;
use App\Actions\Constituents\CreateConstituentAction;
use App\Actions\Constituents\SyncPrimaryContactAction;
use App\Enums\Ability;
use App\Enums\AddressType;
use App\Enums\ConstituentType;
use App\Filament\Concerns\ReportsInvariantViolations;
use App\Filament\Pages\DataHealth;
use App\Filament\Resources\Constituents\ConstituentResource;
use App\Filament\Resources\Constituents\Schemas\AddressFormState;
use App\Filament\Resources\Constituents\Schemas\ConstituentForm;
use App\Filament\Resources\Constituents\Schemas\ConstituentFormState;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\DB;

final class ListConstituents extends ListRecords
{
    use ReportsInvariantViolations;

    protected static string $resource = ConstituentResource::class;

    protected static ?string $title = 'People & Households';

    /**
     * @return list<Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('dataHealth')
                ->label('Data health')
                ->icon(Heroicon::OutlinedClipboardDocumentCheck)
                ->color('gray')
                ->url(DataHealth::getUrl()),
            Action::make('create')
                ->authorize(Ability::ManageConstituents)
                ->label('New constituent')
                ->icon(Heroicon::Plus)
                ->modalWidth(Width::TwoExtraLarge)
                ->modalHeading('New constituent')
                ->modalDescription('A person gets a household of their own. Add family members from their profile.')
                ->modalSubmitActionLabel('Create')
                ->schema(ConstituentForm::components())
                ->action(function (array $data, Action $action, CreateConstituentAction $create, SyncPrimaryContactAction $syncContact, ManageAddressesAction $addresses): void {
                    $type = $data['type'] instanceof ConstituentType ? $data['type'] : ConstituentType::from((string) $data['type']);

                    $constituent = $this->attempt($action, fn () => DB::transaction(function () use ($data, $type, $create, $syncContact, $addresses) {
                        $constituent = $create->handle(ConstituentFormState::toData($data, $type));
                        $syncContact->handle($constituent, $data['email'] ?? null, $data['phone'] ?? null);

                        // A person's address is their household's. An organization keeps its own.
                        $address = AddressFormState::toOptionalData(
                            is_array($data['address'] ?? null) ? $data['address'] : [],
                            $type === ConstituentType::Organization ? AddressType::Work : AddressType::Home,
                        );

                        if ($address !== null) {
                            $addresses->add($constituent->household ?? $constituent, $address);
                        }

                        return $constituent;
                    }));

                    Notification::make()->success()->title(e("{$constituent->display_name} added"))->send();

                    $this->redirect(ConstituentResource::getUrl('view', ['record' => $constituent]));
                }),
        ];
    }
}
