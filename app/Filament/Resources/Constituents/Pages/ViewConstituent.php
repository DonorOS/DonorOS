<?php

declare(strict_types=1);

namespace App\Filament\Resources\Constituents\Pages;

use App\Actions\Addresses\ManageAddressesAction;
use App\Actions\Archiving\ArchiveRecordAction;
use App\Actions\Constituents\MergeConstituentsAction;
use App\Actions\Constituents\SyncPrimaryContactAction;
use App\Actions\Constituents\UpdateConstituentAction;
use App\Actions\Households\ManageHouseholdMembersAction;
use App\Actions\Interactions\CompleteTaskAction;
use App\Actions\Interactions\Data\InteractionData;
use App\Actions\Interactions\LogInteractionAction;
use App\Contracts\Extensions\ContributesToConstituentProfile;
use App\Contracts\Extensions\Data\ProfileSection;
use App\Enums\Ability;
use App\Enums\AddressOwner;
use App\Enums\AddressType;
use App\Enums\ConstituentType;
use App\Enums\HouseholdRole;
use App\Enums\InteractionType;
use App\Enums\ProfileScope;
use App\Enums\TimelineFilter;
use App\Exceptions\InvariantViolationException;
use App\Filament\Concerns\ManagesReceipts;
use App\Filament\Forms\ConstituentSelect;
use App\Filament\Resources\Constituents\ConstituentResource;
use App\Filament\Resources\Constituents\Schemas\AddressForm;
use App\Filament\Resources\Constituents\Schemas\AddressFormState;
use App\Filament\Resources\Constituents\Schemas\ConstituentForm;
use App\Filament\Resources\Constituents\Schemas\ConstituentFormState;
use App\Models\Address;
use App\Models\Constituent;
use App\Models\Household;
use App\Models\Interaction;
use App\Models\Receipt;
use App\Models\User;
use App\Services\Extensions\ExtensionRegistry;
use App\Services\Money\MoneyService;
use App\Services\Organization\OrganizationSettingsService;
use App\Services\Profiles\ConstituentProfileService;
use App\Services\Profiles\Data\ConstituentProfile;
use App\Services\Receipts\Data\ReceiptDocument;
use App\Services\Receipts\ReceiptDocumentService;
use App\Services\Receipts\ReceiptHistoryService;
use App\Services\Receipts\ReceiptRunService;
use App\Services\Timeline\TimelineService;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Components\ToggleButtons;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Concerns\InteractsWithRecord;
use Filament\Resources\Pages\Page;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\View as ViewComponent;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;

/**
 * A constituent's profile: a giving rail beside a timeline.
 *
 * A person who shares a household with someone else can be viewed alone or
 * as the household. The page only holds the choice: the figures come from
 * `ConstituentProfileService` and the timeline from `TimelineService`.
 */
final class ViewConstituent extends Page
{
    use InteractsWithRecord;
    use ManagesReceipts;

    private const int PAGE_SIZE = 25;

    protected static string $resource = ConstituentResource::class;

    protected string $view = 'filament.app.constituents.profile';

    #[Url]
    public string $scope = ProfileScope::Individual->value;

    public string $filter = TimelineFilter::All->value;

    public int $limit = self::PAGE_SIZE;

    /** @var array<string, mixed>|null */
    public ?array $note = [];

    /**
     * The profile for each scope asked for during this request.
     *
     * @var array<string, ConstituentProfile>
     */
    private array $profiles = [];

    public function mount(int|string $record): void
    {
        $this->record = $this->resolveRecord($record);

        $this->getSchema('composer')?->fill();
    }

    public function getTitle(): string
    {
        $profile = $this->profile();

        return $profile->scope === ProfileScope::Household && $profile->household !== null
            ? $profile->household->name
            : $profile->constituent->display_name;
    }

    public function getSubheading(): ?string
    {
        $profile = $this->profile();

        return match (true) {
            $profile->household === null => null,
            $profile->scope === ProfileScope::Household => $profile->household->formal_salutation,
            default => "Dear {$profile->household->informal_salutation}",
        };
    }

    /**
     * @return array<string, string>
     */
    public function getBreadcrumbs(): array
    {
        return [
            ConstituentResource::getUrl() => 'People & Households',
            '#' => $this->getTitle(),
        ];
    }

    public function composer(Schema $schema): Schema
    {
        return $schema
            ->statePath('note')
            ->components([
                Grid::make(4)->schema([
                    Select::make('type')
                        ->hiddenLabel()
                        ->options(InteractionType::class)
                        ->default(InteractionType::Note)
                        ->selectablePlaceholder(false)
                        ->live(),
                    TextInput::make('subject')
                        ->hiddenLabel()
                        ->placeholder('Subject')
                        ->maxLength(255)
                        ->columnSpan(fn (Get $get): int => $get('type') === InteractionType::Task ? 2 : 3),
                    DatePicker::make('due_on')
                        ->hiddenLabel()
                        ->placeholder('Due')
                        ->required()
                        ->visible(fn (Get $get): bool => $get('type') === InteractionType::Task),
                ]),
                Textarea::make('body')
                    ->hiddenLabel()
                    ->placeholder('Write a note, or log a call, email, or meeting')
                    ->rows(2)
                    ->maxLength(5000)
                    ->requiredWithout('subject'),
            ]);
    }

    /**
     * Save what was written in the composer to the timeline. In the
     * household view the note is about the household.
     */
    public function logInteraction(LogInteractionAction $log): void
    {
        Gate::authorize(Ability::ManageConstituents);

        $data = $this->getSchema('composer')?->getState() ?? [];
        $profile = $this->profile();
        $aboutHousehold = $profile->scope === ProfileScope::Household;
        $type = $data['type'] ?? InteractionType::Note;

        try {
            $log->handle(new InteractionData(
                type: $type instanceof InteractionType ? $type : InteractionType::from((string) $type),
                constituent: $aboutHousehold ? null : $profile->constituent,
                household: $aboutHousehold ? $profile->household : null,
                subject: $data['subject'] ?? null,
                body: $data['body'] ?? null,
                dueOn: $data['due_on'] ?? null,
                author: $this->user(),
            ));
        } catch (InvariantViolationException $exception) {
            Notification::make()->danger()->title($exception->getMessage())->send();

            return;
        }

        $this->getSchema('composer')?->fill();

        Notification::make()->success()->title('Added to the timeline')->send();
    }

    public function showMore(): void
    {
        $this->limit += self::PAGE_SIZE;
    }

    public function updatedFilter(): void
    {
        $this->limit = self::PAGE_SIZE;
    }

    public function updatedScope(): void
    {
        $this->limit = self::PAGE_SIZE;
    }

    /**
     * Show a gift recorded from Quick Gift without a reload.
     */
    #[On('gift-recorded')]
    public function refreshProfile(): void {}

    public function completeTaskAction(): Action
    {
        return Action::make('completeTask')
            ->authorize(Ability::ManageConstituents)
            ->label('Complete')
            ->icon(Heroicon::OutlinedCheckCircle)
            ->link()
            ->size('sm')
            ->action(function (array $arguments, Action $action, CompleteTaskAction $complete): void {
                $task = Interaction::query()->whereKey($arguments['task'] ?? null)->firstOrFail();

                $this->attempt($action, fn () => $complete->handle($task));

                Notification::make()->success()->title('Task completed')->send();
            });
    }

    public function changeHouseholdRoleAction(): Action
    {
        return Action::make('changeHouseholdRole')
            ->authorize(Ability::ManageConstituents)
            ->label('Change role')
            ->link()
            ->size('sm')
            ->color('gray')
            ->modalWidth(Width::Small)
            ->modalHeading('Change household role')
            ->schema([
                Select::make('role')
                    ->options(HouseholdRole::class)
                    ->selectablePlaceholder(false)
                    ->required(),
            ])
            ->fillForm(fn (array $arguments): array => ['role' => $this->member($arguments)->household_role])
            ->action(function (array $data, array $arguments, Action $action, ManageHouseholdMembersAction $household): void {
                $role = $data['role'] instanceof HouseholdRole ? $data['role'] : HouseholdRole::from((string) $data['role']);

                $this->attempt($action, fn () => $household->changeRole($this->member($arguments), $role));

                $this->reloadRecord('Household updated');
            });
    }

    public function removeHouseholdMemberAction(): Action
    {
        return Action::make('removeHouseholdMember')
            ->authorize(Ability::ManageConstituents)
            ->label('Remove')
            ->link()
            ->size('sm')
            ->color('gray')
            ->requiresConfirmation()
            ->modalHeading('Remove from this household?')
            ->modalDescription('They move to a household of their own and keep their gifts.')
            ->action(function (array $arguments, Action $action, ManageHouseholdMembersAction $household): void {
                $this->attempt($action, fn () => $household->remove($this->member($arguments)));

                $this->reloadRecord('Household updated');
            });
    }

    public function addAddressAction(): Action
    {
        return Action::make('addAddress')
            ->authorize(Ability::ManageConstituents)
            ->label('Add address')
            ->link()
            ->size('sm')
            ->modalWidth(Width::TwoExtraLarge)
            ->modalHeading('Add an address')
            ->modalSubmitActionLabel('Add address')
            ->schema(fn (): array => [
                ToggleButtons::make('owner')
                    ->label('Who receives mail here?')
                    ->helperText('Mail to one person goes to their own primary address when they have one, and to the household\'s otherwise.')
                    ->options(AddressOwner::class)
                    ->default(AddressOwner::Household)
                    ->inline()
                    ->required()
                    ->visible(fn (): bool => $this->choosesAddressOwner()),
                ...AddressForm::components($this->constituent()->isOrganization() ? AddressType::Work : AddressType::Home),
                Toggle::make('is_primary')
                    ->label('Make this the primary address')
                    ->helperText('The first address is always the primary one.'),
            ])
            ->action(function (array $data, Action $action, ManageAddressesAction $addresses): void {
                $this->attempt($action, fn () => $addresses->add(
                    $this->addressOwner($data),
                    AddressFormState::toData($data),
                    (bool) ($data['is_primary'] ?? false),
                ));

                $this->reloadRecord('Address added');
            });
    }

    public function editAddressAction(): Action
    {
        return Action::make('editAddress')
            ->authorize(Ability::ManageConstituents)
            ->label('Edit')
            ->link()
            ->size('sm')
            ->color('gray')
            ->modalWidth(Width::TwoExtraLarge)
            ->modalHeading('Edit address')
            ->schema(AddressForm::components())
            ->fillForm(fn (array $arguments): array => AddressFormState::fromAddress($this->address($arguments)))
            ->action(function (array $data, array $arguments, Action $action, ManageAddressesAction $addresses): void {
                $this->attempt($action, fn () => $addresses->update($this->address($arguments), AddressFormState::toData($data)));

                $this->reloadRecord('Address saved');
            });
    }

    public function makeAddressPrimaryAction(): Action
    {
        return Action::make('makeAddressPrimary')
            ->authorize(Ability::ManageConstituents)
            ->label('Make primary')
            ->link()
            ->size('sm')
            ->color('gray')
            ->action(function (array $arguments, Action $action, ManageAddressesAction $addresses): void {
                $this->attempt($action, fn () => $addresses->makePrimary($this->address($arguments)));

                $this->reloadRecord('Primary address changed');
            });
    }

    public function removeAddressAction(): Action
    {
        return Action::make('removeAddress')
            ->authorize(Ability::ManageConstituents)
            ->label('Remove')
            ->link()
            ->size('sm')
            ->color('gray')
            ->requiresConfirmation()
            ->modalHeading('Remove this address?')
            ->modalDescription('If it is the primary address, the oldest address that remains takes its place.')
            ->action(function (array $arguments, Action $action, ManageAddressesAction $addresses): void {
                $this->attempt($action, fn () => $addresses->remove($this->address($arguments)));

                $this->reloadRecord('Address removed');
            });
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $profile = $this->profile();

        return [
            'profile' => $profile,
            'timeline' => app(TimelineService::class)->for(
                $profile->constituent,
                $profile->scope,
                TimelineFilter::tryFrom($this->filter) ?? TimelineFilter::All,
                $this->limit,
            ),
            'filters' => TimelineFilter::cases(),
            'money' => app(MoneyService::class),
            'receipts' => $this->statementRecipient() instanceof Household
                ? app(ReceiptHistoryService::class)->forHousehold($this->statementRecipient())
                : app(ReceiptHistoryService::class)->forConstituent($this->constituent()),
            'extensionSections' => $this->extensionSections(),
        ];
    }

    /**
     * The sections that enabled extensions add to the side column, for
     * this user, keyed by the extension's slug and the section's own key.
     *
     * @return array<string, ProfileSection>
     */
    private function extensionSections(): array
    {
        $sections = [];

        $added = app(ExtensionRegistry::class)->gather(
            ContributesToConstituentProfile::class,
            fn (ContributesToConstituentProfile $extension): array => $extension->profileSections(),
        );

        foreach ($added as $slug => $fromExtension) {
            foreach ($fromExtension as $section) {
                if ($section->ability === null || Gate::allows($section->ability)) {
                    $sections[$slug.'-'.$section->key] = $section;
                }
            }
        }

        return $sections;
    }

    /**
     * The actions that enabled extensions add to the More menu.
     *
     * @return list<Action>
     */
    private function extensionActions(): array
    {
        $actions = [];

        $added = app(ExtensionRegistry::class)->gather(
            ContributesToConstituentProfile::class,
            fn (ContributesToConstituentProfile $extension): array => $extension->profileActions($this->constituent()),
        );

        foreach ($added as $fromExtension) {
            array_push($actions, ...$fromExtension);
        }

        return $actions;
    }

    /**
     * @return list<Action|ActionGroup>
     */
    protected function getHeaderActions(): array
    {
        return [
            $this->editAction(),
            $this->annualStatementAction(),
            ActionGroup::make([
                $this->addHouseholdMemberAction(),
                $this->mergeAction(),
                $this->archiveAction(),
                $this->restoreAction(),
                ...$this->extensionActions(),
            ])->label('More')->button()->color('gray'),
        ];
    }

    /**
     * A year's giving statement: for this person, or for the household when
     * the household is on show. It previews as it will be issued.
     */
    private function annualStatementAction(): Action
    {
        return Action::make('annualStatement')
            ->authorize(Ability::ManageGifts)
            ->label('Annual statement')
            ->icon(Heroicon::OutlinedDocumentText)
            ->color('gray')
            ->modalWidth(Width::FourExtraLarge)
            ->modalHeading(fn (): string => $this->statementRecipient() instanceof Household
                ? "Annual statement for {$this->statementRecipient()->name}"
                : "Annual statement for {$this->constituent()->display_name}")
            ->modalDescription(fn (): string => $this->statementRecipient() instanceof Household
                ? 'A joint statement lists the gifts of every member of the household, each counted once. Soft credits are recognition and are left out.'
                : 'A statement lists this donor\'s own gifts. Soft credits are recognition and are left out.')
            ->modalSubmitActionLabel('Issue statement')
            ->schema(fn (): array => [
                Select::make('year')
                    ->label('Tax year')
                    ->options(app(ReceiptRunService::class)->statementYears())
                    ->default((int) now()->year - 1)
                    ->selectablePlaceholder(false)
                    ->live()
                    ->required(),
                ViewComponent::make('filament.app.receipts.preview')
                    ->viewData(fn (Get $get): array => $this->receiptPreview(fn (): ReceiptDocument => $this->statementDocument((int) $get('year')))),
                $this->deliveryField($this->statementRecipient()),
            ])
            ->action(function (array $data, Action $action): void {
                $receipt = $this->attempt($action, fn () => $this->issueAndDeliver(
                    $this->statementDocument((int) $data['year']),
                    (string) $data['delivery'],
                ));

                $this->notifyIssued($receipt);
                $this->receiptChanged();
            });
    }

    /**
     * Who a statement issued from this page is for: the household when the
     * household is on show, and this constituent otherwise.
     */
    private function statementRecipient(): Constituent|Household
    {
        $profile = $this->profile();

        return $profile->scope === ProfileScope::Household && $profile->household !== null
            ? $profile->household
            : $this->constituent();
    }

    private function statementDocument(int $year): ReceiptDocument
    {
        $recipient = $this->statementRecipient();
        $documents = app(ReceiptDocumentService::class);
        $currency = app(OrganizationSettingsService::class)->currency();

        return $recipient instanceof Household
            ? $documents->forHouseholdYear($recipient, $year, $currency)
            : $documents->forConstituentYear($recipient, $year, $currency);
    }

    /**
     * @return Builder<Receipt>
     */
    protected function receiptsInScope(): Builder
    {
        $recipient = $this->statementRecipient();
        $history = app(ReceiptHistoryService::class);

        return $recipient instanceof Household
            ? $history->householdReceipts($recipient)
            : $history->constituentReceipts($recipient);
    }

    protected function receiptChanged(): void
    {
        $this->redirect(ConstituentResource::getUrl('view', ['record' => $this->constituent(), 'scope' => $this->scope]));
    }

    private function editAction(): Action
    {
        return Action::make('edit')
            ->authorize(Ability::ManageConstituents)
            ->label('Edit')
            ->icon(Heroicon::OutlinedPencilSquare)
            ->color('gray')
            ->modalWidth(Width::TwoExtraLarge)
            ->modalHeading(fn (): string => "Edit {$this->constituent()->display_name}")
            ->schema(fn (): array => ConstituentForm::components($this->constituent()->type))
            ->fillForm(fn (): array => ConstituentFormState::fromConstituent($this->constituent()))
            ->action(function (array $data, Action $action, UpdateConstituentAction $update, SyncPrimaryContactAction $syncContact): void {
                $this->attempt($action, fn () => DB::transaction(function () use ($data, $update, $syncContact): void {
                    $constituent = $update->handle(
                        $this->constituent(),
                        ConstituentFormState::toData($data, $this->constituent()->type),
                    );

                    $syncContact->handle($constituent, $data['email'] ?? null, $data['phone'] ?? null);
                }));

                $this->reloadRecord('Changes saved');
            });
    }

    private function addHouseholdMemberAction(): Action
    {
        return Action::make('addHouseholdMember')
            ->authorize(Ability::ManageConstituents)
            ->label('Add household member')
            ->icon(Heroicon::OutlinedUserPlus)
            ->visible(fn (): bool => $this->constituent()->household_id !== null)
            ->modalWidth(Width::Large)
            ->modalHeading('Add a household member')
            ->modalDescription('They leave their current household and bring their gifts with them.')
            ->schema(fn (): array => [
                ConstituentSelect::make('member_id')
                    ->label('Person')
                    ->only(ConstituentType::Individual)
                    ->excluding(...$this->profile()->members->pluck('id')->map(fn (mixed $id): int => (int) $id)->all())
                    ->required(),
                Select::make('role')
                    ->options(HouseholdRole::class)
                    ->default(HouseholdRole::Spouse)
                    ->selectablePlaceholder(false)
                    ->required(),
            ])
            ->action(function (array $data, Action $action, ManageHouseholdMembersAction $household): void {
                $role = $data['role'] instanceof HouseholdRole ? $data['role'] : HouseholdRole::from((string) $data['role']);

                $this->attempt($action, fn () => $household->add(
                    $this->constituent()->household()->firstOrFail(),
                    Constituent::query()->whereKey($data['member_id'])->firstOrFail(),
                    $role,
                ));

                $this->reloadRecord('Household updated');
            });
    }

    private function mergeAction(): Action
    {
        return Action::make('merge')
            ->authorize(Ability::ManageConstituents)
            ->label('Merge duplicates')
            ->icon(Heroicon::OutlinedArrowsRightLeft)
            ->visible(fn (): bool => ! $this->constituent()->isArchived())
            ->modalWidth(Width::Large)
            ->modalHeading(fn (): string => "Merge a duplicate into {$this->constituent()->display_name}")
            ->modalDescription('Contact details, notes, pledges, and soft credits move to this record. The duplicate\'s posted gifts are reversed and recorded again for this donor, so totals do not change. This cannot be undone.')
            ->modalSubmitActionLabel('Merge')
            ->schema(fn (): array => [
                ConstituentSelect::make('duplicate_id')
                    ->label('Duplicate record')
                    ->only($this->constituent()->type)
                    ->excluding($this->constituent()->id)
                    ->required(),
            ])
            ->action(function (array $data, Action $action, MergeConstituentsAction $merge): void {
                $this->attempt($action, fn () => $merge->handle(
                    $this->constituent(),
                    Constituent::query()->whereKey($data['duplicate_id'])->firstOrFail(),
                    $this->user(),
                ));

                $this->reloadRecord('Records merged');
            });
    }

    private function archiveAction(): Action
    {
        return Action::make('archive')
            ->authorize(Ability::ManageConstituents)
            ->label('Archive')
            ->icon(Heroicon::OutlinedArchiveBox)
            ->visible(fn (): bool => ! $this->constituent()->isArchived())
            ->requiresConfirmation()
            ->modalHeading(fn (): string => "Archive {$this->constituent()->display_name}?")
            ->modalDescription('They stay in every report and total, and are no longer offered for new gifts.')
            ->action(function (ArchiveRecordAction $archive): void {
                $archive->archive($this->constituent());

                $this->reloadRecord('Archived');
            });
    }

    private function restoreAction(): Action
    {
        return Action::make('restore')
            ->authorize(Ability::ManageConstituents)
            ->label('Restore')
            ->icon(Heroicon::OutlinedArrowUturnLeft)
            ->visible(fn (): bool => $this->constituent()->isArchived())
            ->action(function (ArchiveRecordAction $archive): void {
                $archive->restore($this->constituent());

                $this->reloadRecord('Restored');
            });
    }

    private function profile(): ConstituentProfile
    {
        return $this->profiles[$this->scope] ??= app(ConstituentProfileService::class)->for(
            $this->constituent(),
            ProfileScope::tryFrom($this->scope) ?? ProfileScope::Individual,
        );
    }

    private function reloadRecord(string $message): void
    {
        Notification::make()->success()->title($message)->send();

        $this->redirect(ConstituentResource::getUrl('view', ['record' => $this->constituent(), 'scope' => $this->scope]));
    }

    /**
     * The household member an action was called for.
     *
     * @param  array<string, mixed>  $arguments
     */
    private function member(array $arguments): Constituent
    {
        return Constituent::query()
            ->where('household_id', $this->constituent()->household_id)
            ->whereKey($arguments['member'] ?? null)
            ->firstOrFail();
    }

    /**
     * The address an action was called for: one of the constituent's own, or
     * one of their household's.
     *
     * @param  array<string, mixed>  $arguments
     */
    private function address(array $arguments): Address
    {
        $constituent = $this->constituent();

        return Address::query()
            ->whereKey($arguments['address'] ?? null)
            ->where(fn (Builder $owned) => $owned
                ->where('constituent_id', $constituent->id)
                ->when(
                    $constituent->household_id !== null,
                    fn (Builder $owned) => $owned->orWhere('household_id', $constituent->household_id),
                ))
            ->firstOrFail();
    }

    /**
     * Who a new address belongs to. An organization keeps its own. A person's
     * is their household's, unless it was entered for the person alone.
     *
     * @param  array<string, mixed>  $data
     */
    private function addressOwner(array $data): Household|Constituent
    {
        $constituent = $this->constituent();
        $household = $constituent->household;

        if ($household === null) {
            return $constituent;
        }

        $owner = $data['owner'] ?? AddressOwner::Household;
        $owner = $owner instanceof AddressOwner ? $owner : AddressOwner::from((string) $owner);

        return $owner === AddressOwner::Constituent && $this->choosesAddressOwner()
            ? $constituent
            : $household;
    }

    /**
     * Whether a new address can be the person's alone: only when they are
     * viewed as an individual and share their household with someone.
     */
    private function choosesAddressOwner(): bool
    {
        $profile = $this->profile();

        return $profile->hasHouseholdView && $profile->scope === ProfileScope::Individual;
    }

    private function constituent(): Constituent
    {
        $constituent = $this->getRecord();

        abort_unless($constituent instanceof Constituent, 404);

        return $constituent;
    }

    private function user(): ?User
    {
        $user = Auth::user();

        return $user instanceof User ? $user : null;
    }
}
