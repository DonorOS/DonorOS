<?php

declare(strict_types=1);

namespace DonorOS\Webhooks\Filament\Pages;

use App\Contracts\Extensions\PublicDemo;
use App\Enums\Ability;
use App\Filament\Concerns\HasSettingsSubNavigation;
use App\Filament\Concerns\ReportsInvariantViolations;
use App\Filament\Concerns\RequiresAbility;
use App\Filament\Pages\Extensions;
use DonorOS\Webhooks\Actions\QueueDeliveriesAction;
use DonorOS\Webhooks\Actions\RetryDeliveryAction;
use DonorOS\Webhooks\Enums\DeliveryStatus;
use DonorOS\Webhooks\Models\WebhookDelivery;
use DonorOS\Webhooks\Models\WebhookEndpoint;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Locked;

/**
 * What was sent to one endpoint, and what became of each request: the
 * status the receiver answered with, how long it took, and how many times
 * it was tried. A delivery that failed can be sent again from here.
 */
final class WebhookDeliveries extends Page implements HasTable
{
    use HasSettingsSubNavigation;
    use InteractsWithTable;
    use ReportsInvariantViolations;
    use RequiresAbility;

    protected static ?string $slug = 'settings/extensions/webhooks/{endpoint}';

    protected static bool $shouldRegisterNavigation = false;

    protected string $view = 'donoros-webhooks::deliveries';

    #[Locked]
    public int $endpointId;

    private ?WebhookEndpoint $current = null;

    protected static function ability(): Ability
    {
        return Ability::ManageExtensions;
    }

    public function mount(int|string $endpoint): void
    {
        $this->endpointId = WebhookEndpoint::query()->findOrFail($endpoint)->id;
    }

    private function endpoint(): WebhookEndpoint
    {
        return $this->current ??= WebhookEndpoint::query()->findOrFail($this->endpointId);
    }

    public function getTitle(): string
    {
        return $this->endpoint()->name;
    }

    public function getSubheading(): string
    {
        return 'Deliveries to '.$this->endpoint()->url;
    }

    /**
     * @return array<string, string>
     */
    public function getBreadcrumbs(): array
    {
        return Extensions::breadcrumbsTo([
            Webhooks::getUrl() => 'Outbound Webhooks',
            '#' => $this->endpoint()->name,
        ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn (): Builder => WebhookDelivery::query()->where('endpoint_id', $this->endpointId))
            ->columns([
                TextColumn::make('created_at')
                    ->label('Sent')
                    ->dateTime('M j, Y g:i:s a')
                    ->description(fn (WebhookDelivery $record): string => $record->uuid),
                TextColumn::make('event')
                    ->fontFamily('mono')
                    ->description(fn (WebhookDelivery $record): ?string => $record->is_test ? 'Test event' : null),
                TextColumn::make('status')
                    ->badge()
                    ->state(fn (WebhookDelivery $record): string => $record->outcomeLabel())
                    ->color(fn (WebhookDelivery $record): string => $record->outcomeColor())
                    ->description(fn (WebhookDelivery $record): ?string => $record->isSimulated()
                        ? 'The public demo sends no requests.'
                        : $record->error),
                TextColumn::make('response_status')
                    ->label('Response')
                    ->placeholder('—')
                    ->alignEnd(),
                TextColumn::make('duration_ms')
                    ->label('Time')
                    ->state(fn (WebhookDelivery $record): ?string => $record->duration_ms === null ? null : number_format($record->duration_ms).' ms')
                    ->placeholder('—')
                    ->alignEnd(),
                TextColumn::make('attempts')
                    ->alignEnd()
                    ->description(fn (WebhookDelivery $record): ?string => $record->next_attempt_at === null
                        ? null
                        : 'Next '.$record->next_attempt_at->diffForHumans()),
            ])
            ->filters([
                SelectFilter::make('status')->options(DeliveryStatus::class),
            ])
            ->recordActions([
                Action::make('retry')
                    ->label('Retry')
                    ->icon(Heroicon::OutlinedArrowPath)
                    ->color('gray')
                    ->visible(fn (WebhookDelivery $record): bool => $record->status === DeliveryStatus::Failed)
                    ->action(function (WebhookDelivery $record, Action $action, RetryDeliveryAction $retry): void {
                        $this->attempt($action, fn (): WebhookDelivery => $retry->handle($record));

                        Notification::make()->success()->title('Delivery sent again')->send();
                    }),
            ])
            ->emptyStateHeading('Nothing has been sent yet')
            ->emptyStateDescription('Deliveries appear here as events are raised. Send a test event to try the endpoint.')
            ->defaultSort('id', 'desc')
            ->paginated([25, 50, 100]);
    }

    /**
     * @return list<Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('sendTest')
                ->label('Send test event')
                ->icon(Heroicon::OutlinedPaperAirplane)
                ->color('gray')
                ->action(function (QueueDeliveriesAction $queue, PublicDemo $demo): void {
                    $queue->test($this->endpoint());

                    Notification::make()
                        ->success()
                        ->title(e($demo->isEnabled() ? 'Test event simulated' : 'Test event sent'))
                        ->send();
                }),
        ];
    }
}
