<?php

declare(strict_types=1);

namespace DonorOS\Webhooks\Filament\Pages;

use App\Contracts\Extensions\PublicDemo;
use App\Enums\Ability;
use App\Enums\DomainEventType;
use App\Filament\Concerns\HasSettingsSubNavigation;
use App\Filament\Concerns\ReportsInvariantViolations;
use App\Filament\Concerns\RequiresAbility;
use App\Filament\Pages\Extensions;
use DonorOS\Webhooks\Actions\Data\EndpointData;
use DonorOS\Webhooks\Actions\ManageEndpointsAction;
use DonorOS\Webhooks\Actions\QueueDeliveriesAction;
use DonorOS\Webhooks\Models\WebhookEndpoint;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Component;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * The endpoints events are sent to. An admin adds one, chooses its events,
 * and is shown its signing secret once. From here an endpoint is tested,
 * paused, given a new secret, or removed.
 */
final class Webhooks extends Page implements HasTable
{
    use HasSettingsSubNavigation;
    use InteractsWithTable;
    use ReportsInvariantViolations;
    use RequiresAbility;

    protected static ?string $title = 'Outbound Webhooks';

    protected static ?string $slug = 'settings/extensions/webhooks';

    protected static bool $shouldRegisterNavigation = false;

    protected string $view = 'donoros-webhooks::endpoints';

    /**
     * A signing secret that was just made, for the one time it is shown.
     *
     * @var array{name: string, secret: string}|null
     */
    public ?array $revealed = null;

    protected static function ability(): Ability
    {
        return Ability::ManageExtensions;
    }

    public function getSubheading(): string
    {
        return 'Send a signed request to an address you choose when something changes in DonorOS.';
    }

    /**
     * @return array<string, string>
     */
    public function getBreadcrumbs(): array
    {
        return Extensions::breadcrumbsTo(['#' => 'Outbound Webhooks']);
    }

    public function dismissSecret(): void
    {
        $this->revealed = null;
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn (): Builder => WebhookEndpoint::query()->with('latestDelivery'))
            ->columns([
                TextColumn::make('name')
                    ->weight('medium')
                    ->description(fn (WebhookEndpoint $record): string => $record->url)
                    ->searchable(['name', 'url']),
                TextColumn::make('events')
                    ->state(fn (WebhookEndpoint $record): string => count($record->events) === 1 ? '1 event' : count($record->events).' events')
                    ->tooltip(fn (WebhookEndpoint $record): string => implode(', ', array_map(
                        fn (string $event): string => DomainEventType::tryFrom($event)?->getLabel() ?? $event,
                        $record->events,
                    ))),
                TextColumn::make('is_active')
                    ->label('Status')
                    ->badge()
                    ->state(fn (WebhookEndpoint $record): string => $record->is_active ? 'Active' : 'Paused')
                    ->color(fn (WebhookEndpoint $record): string => $record->is_active ? 'success' : 'gray'),
                TextColumn::make('latestDelivery.status')
                    ->label('Last delivery')
                    ->badge()
                    ->state(fn (WebhookEndpoint $record): ?string => $record->latestDelivery?->outcomeLabel())
                    ->color(fn (WebhookEndpoint $record): string => $record->latestDelivery?->outcomeColor() ?? 'gray')
                    ->placeholder('None yet')
                    ->description(fn (WebhookEndpoint $record): ?string => $record->latestDelivery?->created_at?->diffForHumans()),
            ])
            ->recordActions([
                Action::make('deliveries')
                    ->label('Deliveries')
                    ->icon(Heroicon::OutlinedQueueList)
                    ->color('gray')
                    ->url(fn (WebhookEndpoint $record): string => WebhookDeliveries::getUrl(['endpoint' => $record->id])),
                Action::make('sendTest')
                    ->label('Send test event')
                    ->icon(Heroicon::OutlinedPaperAirplane)
                    ->color('gray')
                    ->action(function (WebhookEndpoint $record, QueueDeliveriesAction $queue, PublicDemo $demo): void {
                        $queue->test($record);

                        Notification::make()
                            ->success()
                            ->title(e($demo->isEnabled() ? "Test event simulated for {$record->name}" : "Test event sent to {$record->name}"))
                            ->body('Its result is in the delivery log.')
                            ->send();
                    }),
                ActionGroup::make([
                    Action::make('edit')
                        ->label('Edit')
                        ->icon(Heroicon::OutlinedPencilSquare)
                        ->modalWidth(Width::TwoExtraLarge)
                        ->modalHeading(fn (WebhookEndpoint $record): string => "Edit {$record->name}")
                        ->modalSubmitActionLabel('Save endpoint')
                        ->fillForm(fn (WebhookEndpoint $record): array => [
                            'name' => $record->name,
                            'url' => $record->url,
                            'events' => $record->events,
                            'includes_contact' => $record->includes_contact,
                        ])
                        ->schema(self::endpointFields())
                        ->action(function (WebhookEndpoint $record, array $data, Action $action, ManageEndpointsAction $endpoints): void {
                            $endpoint = $this->attempt($action, fn (): WebhookEndpoint => $endpoints->update($record, self::endpointData($data)));

                            Notification::make()->success()->title(e("{$endpoint->name} saved"))->send();
                        }),
                    Action::make('pause')
                        ->label('Pause')
                        ->icon(Heroicon::OutlinedPause)
                        ->visible(fn (WebhookEndpoint $record): bool => $record->is_active)
                        ->requiresConfirmation()
                        ->modalHeading(fn (WebhookEndpoint $record): string => "Pause {$record->name}?")
                        ->modalDescription('Nothing is sent to it while it is paused, and events raised in the meantime are not kept for it.')
                        ->modalSubmitActionLabel('Pause')
                        ->action(function (WebhookEndpoint $record, ManageEndpointsAction $endpoints): void {
                            $endpoints->pause($record);

                            Notification::make()->success()->title(e("{$record->name} is paused"))->send();
                        }),
                    Action::make('resume')
                        ->label('Resume')
                        ->icon(Heroicon::OutlinedPlay)
                        ->visible(fn (WebhookEndpoint $record): bool => ! $record->is_active)
                        ->action(function (WebhookEndpoint $record, Action $action, ManageEndpointsAction $endpoints): void {
                            $this->attempt($action, fn (): WebhookEndpoint => $endpoints->resume($record));

                            Notification::make()->success()->title(e("{$record->name} is active again"))->send();
                        }),
                    Action::make('rotateSecret')
                        ->label('Rotate secret')
                        ->icon(Heroicon::OutlinedKey)
                        ->requiresConfirmation()
                        ->modalHeading(fn (WebhookEndpoint $record): string => "Rotate the secret of {$record->name}?")
                        ->modalDescription('Requests are signed with the new secret at once. Until the receiver has it, it will refuse them.')
                        ->modalSubmitActionLabel('Rotate secret')
                        ->action(function (WebhookEndpoint $record, ManageEndpointsAction $endpoints): void {
                            $this->reveal($endpoints->rotateSecret($record));
                        }),
                    Action::make('delete')
                        ->label('Delete')
                        ->icon(Heroicon::OutlinedTrash)
                        ->requiresConfirmation()
                        ->modalHeading(fn (WebhookEndpoint $record): string => "Delete {$record->name}?")
                        ->modalDescription('The endpoint and its delivery log are removed. This cannot be undone.')
                        ->modalSubmitActionLabel('Delete endpoint')
                        ->action(function (WebhookEndpoint $record, ManageEndpointsAction $endpoints): void {
                            $endpoints->delete($record);

                            Notification::make()->success()->title(e("{$record->name} deleted"))->send();
                        }),
                ]),
            ])
            ->emptyStateHeading('No endpoints yet')
            ->emptyStateDescription('Add an endpoint to start sending events.')
            ->defaultSort('name')
            ->paginated([25, 50]);
    }

    /**
     * @return list<Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('addEndpoint')
                ->label('Add endpoint')
                ->icon(Heroicon::Plus)
                ->modalWidth(Width::TwoExtraLarge)
                ->modalHeading('Add an endpoint')
                ->modalDescription('Its signing secret is shown once, after it is saved.')
                ->modalSubmitActionLabel('Add endpoint')
                ->schema(self::endpointFields())
                ->action(function (array $data, Action $action, ManageEndpointsAction $endpoints): void {
                    $this->reveal($this->attempt($action, fn (): WebhookEndpoint => $endpoints->create(self::endpointData($data))));
                }),
        ];
    }

    /**
     * Show an endpoint's new secret, this once.
     */
    private function reveal(WebhookEndpoint $endpoint): void
    {
        $this->revealed = ['name' => $endpoint->name, 'secret' => $endpoint->secret];
    }

    /**
     * @return list<Component>
     */
    private static function endpointFields(): array
    {
        $events = DomainEventType::cases();

        return [
            TextInput::make('name')
                ->placeholder('Automation')
                ->required()
                ->maxLength(100),
            TextInput::make('url')
                ->label('Address')
                ->placeholder('https://example.org/hooks/donoros')
                ->helperText('Events are sent here. Use an https:// address that can be reached from the internet.')
                ->required()
                ->maxLength(2048),
            CheckboxList::make('events')
                ->options(array_combine(
                    array_map(fn (DomainEventType $event): string => $event->value, $events),
                    array_map(fn (DomainEventType $event): string => $event->getLabel(), $events),
                ))
                ->descriptions(array_combine(
                    array_map(fn (DomainEventType $event): string => $event->value, $events),
                    array_map(fn (DomainEventType $event): string => $event->getDescription(), $events),
                ))
                ->columns(2)
                ->bulkToggleable()
                ->required(),
            Toggle::make('includes_contact')
                ->label('Include the constituent\'s name and email address')
                ->helperText('Every event carries ids, amounts, and dates. Turn this on only if the receiver needs to know who.'),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function endpointData(array $data): EndpointData
    {
        return new EndpointData(
            name: (string) ($data['name'] ?? ''),
            url: (string) ($data['url'] ?? ''),
            events: array_values(array_filter(array_map(
                fn (mixed $event): ?DomainEventType => is_string($event) ? DomainEventType::tryFrom($event) : null,
                (array) ($data['events'] ?? []),
            ))),
            includesContact: (bool) ($data['includes_contact'] ?? false),
        );
    }
}
