<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Actions\Assistant\ContinueAssistantAction;
use App\Actions\Assistant\TestAssistantAction;
use App\Actions\Assistant\UpdateAssistantSettingsAction;
use App\Actions\Mcp\CreateMcpTokenAction;
use App\Actions\Mcp\RevokeMcpAccessAction;
use App\Actions\Mcp\UpdateMcpSettingsAction;
use App\Enums\Ability;
use App\Enums\DuotoneIcon;
use App\Enums\McpTier;
use App\Enums\McpTokenLifetime;
use App\Exceptions\InvariantViolationException;
use App\Filament\Concerns\ReportsInvariantViolations;
use App\Filament\Forms\MoneyInput;
use App\Mcp\Servers\DonorOsServer;
use App\Models\AssistantConversation;
use App\Models\User;
use App\Services\Assistant\AssistantDrivers;
use App\Services\Assistant\AssistantService;
use App\Services\Assistant\AssistantUsageService;
use App\Services\Demo\DemoMode;
use App\Services\Mcp\AiConnectionsService;
use App\Services\Money\MoneyService;
use App\Services\Organization\OrganizationSettingsService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Auth\Access\AuthorizationException;
use InvalidArgumentException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;

/**
 * Where each person connects their own AI to DonorOS, sees what it may do
 * for them, and disconnects it (RFC 003, section 7). Every role may come
 * here: a person connects as themselves, and their AI can do only what
 * their role can. The organization's switches and disconnecting everyone
 * are for those who manage settings.
 */
final class AiConnections extends Page
{
    use ReportsInvariantViolations;

    public const array TABS = [
        'connect' => 'Connect',
        'assistant' => 'Assistant',
        'playbook' => 'Playbook & Commands',
        'safety' => 'Safety & Activity',
    ];

    /**
     * The AI apps the Connect tab has a guide for, in the order shown.
     */
    public const array CLIENTS = [
        'claude' => 'Claude',
        'chatgpt' => 'ChatGPT',
        'claude-code' => 'Claude Code',
        'grok-build' => 'Grok Build',
        'vscode' => 'VS Code',
        'server' => 'On the server',
    ];

    protected static ?string $title = 'AI Connections';

    protected static ?string $slug = 'ai';

    protected static string|BackedEnum|null $navigationIcon = DuotoneIcon::Plugs;

    protected static ?int $navigationSort = 6;

    protected string $view = 'filament.app.ai-connections';

    #[Url]
    public string $tab = 'connect';

    /**
     * A token just made, shown once and then forgotten.
     */
    #[Locked]
    public ?string $newToken = null;

    #[Locked]
    public ?string $newTokenName = null;

    public static function canAccess(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof User && $user->isActive();
    }

    public function getSubheading(): string
    {
        return 'Connect the AI you already use. It reads and drafts as you, within your role, and never posts, receipts, or charges.';
    }

    public function mount(): void
    {
        if (! array_key_exists($this->tab, self::TABS)) {
            $this->tab = 'connect';
        }
    }

    public function forgetNewToken(): void
    {
        $this->newToken = null;
        $this->newTokenName = null;
    }

    public function createTokenAction(): Action
    {
        return Action::make('createToken')
            ->label('Create a token')
            ->icon(Heroicon::OutlinedKey)
            ->color('gray')
            ->modalWidth(Width::Large)
            ->modalHeading('Create a personal access token')
            ->modalDescription('For Claude Code, Grok Build, a script, or the server\'s own command line. The token is shown once.')
            ->modalSubmitActionLabel('Create token')
            ->schema(fn (AiConnectionsService $connections): array => [
                TextInput::make('name')
                    ->label('Where it will be used')
                    ->placeholder('Claude Code on my laptop')
                    ->required()
                    ->maxLength(80),
                Radio::make('tier')
                    ->label('What it may do')
                    ->options([
                        McpTier::Read->value => 'Read only',
                        McpTier::Draft->value => 'Read and draft',
                    ])
                    ->descriptions([
                        McpTier::Read->value => McpTier::Read->getDescription(),
                        McpTier::Draft->value => $connections->draftRefusal($this->user()) ?? McpTier::Draft->getDescription(),
                    ])
                    ->disableOptionWhen(fn (string $value): bool => $value === McpTier::Draft->value && $connections->draftRefusal($this->user()) !== null)
                    ->default(McpTier::Read->value)
                    ->required(),
                Select::make('lifetime')
                    ->label('Expires')
                    ->options([
                        McpTokenLifetime::Month->value => 'In 30 days',
                        McpTokenLifetime::Quarter->value => 'In 90 days',
                        McpTokenLifetime::Year->value => 'In a year',
                    ])
                    ->default(McpTokenLifetime::Quarter->value)
                    ->selectablePlaceholder(false)
                    ->required(),
            ])
            ->action(function (array $data, Action $action, CreateMcpTokenAction $create): void {
                $result = $this->attempt($action, fn () => $create->handle(
                    $this->user(),
                    (string) $data['name'],
                    McpTier::from((string) $data['tier']),
                    McpTokenLifetime::from((string) $data['lifetime']),
                ));

                $this->newToken = $result->accessToken;
                $this->newTokenName = $result->getToken()?->name;
                $this->tab = 'safety';
            });
    }

    public function revokeAction(): Action
    {
        return Action::make('revoke')
            ->label('Disconnect')
            ->link()
            ->color('gray')
            ->requiresConfirmation()
            ->modalHeading(fn (array $arguments): string => "Disconnect {$this->connectionName($arguments)}?")
            ->modalDescription('It stops working at once. Connecting again takes a new approval or a new token.')
            ->modalSubmitActionLabel('Disconnect')
            ->action(function (array $arguments, Action $action, RevokeMcpAccessAction $revoke): void {
                $name = $this->connectionName($arguments);

                $this->attempt($action, function () use ($arguments, $revoke): void {
                    if (($arguments['kind'] ?? null) === 'app') {
                        $revoke->client($this->user(), (string) $arguments['key']);

                        return;
                    }

                    $revoke->token($this->user(), (string) $arguments['key']);
                });

                Notification::make()->success()->title(e("{$name} is disconnected"))->send();
            });
    }

    public function revokeMineAction(): Action
    {
        return Action::make('revokeMine')
            ->label('Disconnect all of mine')
            ->color('gray')
            ->size('sm')
            ->requiresConfirmation()
            ->modalHeading('Disconnect all of your AI connections?')
            ->modalDescription('Every app you approved and every token you made stops working at once.')
            ->modalSubmitActionLabel('Disconnect all')
            ->action(function (Action $action, RevokeMcpAccessAction $revoke): void {
                $count = $this->attempt($action, fn (): int => $revoke->everythingFor($this->user()));

                Notification::make()->success()->title(e($count === 1 ? 'One connection disconnected' : "{$count} connections disconnected"))->send();
            });
    }

    public function revokeEveryoneAction(): Action
    {
        return Action::make('revokeEveryone')
            ->label('Disconnect everyone')
            ->color('danger')
            ->outlined()
            ->size('sm')
            ->authorize(fn (): bool => $this->user()->allows(Ability::ManageSettings))
            ->requiresConfirmation()
            ->modalHeading('Disconnect every AI connection in the organization?')
            ->modalDescription('Every person\'s apps and tokens stop working at once. Each person can connect again.')
            ->modalSubmitActionLabel('Disconnect everyone')
            ->action(function (Action $action, RevokeMcpAccessAction $revoke): void {
                $count = $this->attempt($action, fn (): int => $revoke->everyone());

                Notification::make()->success()->title(e($count === 1 ? 'One connection disconnected' : "{$count} connections disconnected"))->send();
            });
    }

    public function switchesAction(): Action
    {
        return Action::make('switches')
            ->label('Change')
            ->color('gray')
            ->size('sm')
            ->authorize(fn (): bool => $this->user()->allows(Ability::ManageSettings))
            ->modalWidth(Width::Large)
            ->modalHeading('AI connections for the organization')
            ->modalSubmitActionLabel('Save')
            ->fillForm(fn (OrganizationSettingsService $organization): array => [
                'enabled' => $organization->current()->mcp_enabled,
                'read_only' => $organization->current()->mcp_read_only,
            ])
            ->schema([
                Toggle::make('enabled')
                    ->label('Allow AI connections')
                    ->helperText('Off, no AI app or token reaches DonorOS, and nothing is offered to connect.'),
                Toggle::make('read_only')
                    ->label('Limit AI connections to reading')
                    ->helperText('On, no AI connection drafts anything, whatever a person approved, and the assistant prepares nothing to save.'),
            ])
            ->action(function (array $data, Action $action, UpdateMcpSettingsAction $update): void {
                $this->attempt($action, fn () => $update->handle((bool) $data['enabled'], (bool) $data['read_only']));

                Notification::make()->success()->title('AI connections updated')->send();
            });
    }

    /**
     * Turn the assistant inside the workspace on or off, and cap what it
     * may spend (RFC 004, section 6).
     */
    public function assistantAction(): Action
    {
        return Action::make('assistant')
            ->label('Change')
            ->color('gray')
            ->size('sm')
            ->authorize(fn (): bool => $this->user()->allows(Ability::ManageSettings))
            ->hidden(fn (DemoMode $demo): bool => $demo->isEnabled())
            ->modalWidth(Width::Large)
            ->modalHeading('The assistant')
            ->modalSubmitActionLabel('Save')
            ->fillForm(fn (OrganizationSettingsService $organization): array => [
                'enabled' => $organization->current()->assistant_enabled,
                'limit' => $organization->current()->assistant_monthly_limit_cents,
            ])
            ->schema([
                Toggle::make('enabled')
                    ->label('Offer the assistant to staff')
                    ->helperText('On, a question and the records it takes to answer it go to the AI provider set on the server.'),
                MoneyInput::make('limit')
                    ->label('Monthly limit')
                    ->helperText('In US dollars, by DonorOS\'s own estimate. At the limit, the assistant stops until the next month. Leave it empty for none. Set one with the provider as well: its bill is the one that counts.'),
            ])
            ->action(function (array $data, Action $action, UpdateAssistantSettingsAction $update): void {
                $this->attempt($action, fn () => $update->handle((bool) $data['enabled'], $data['limit']));

                Notification::make()->success()->title('Assistant updated')->send();
            });
    }

    public function testAssistantAction(): Action
    {
        return Action::make('testAssistant')
            ->label('Test the connection')
            ->color('gray')
            ->size('sm')
            ->authorize(fn (): bool => $this->user()->allows(Ability::ManageSettings))
            ->visible(fn (AssistantService $assistant, DemoMode $demo): bool => $assistant->isConnected() && ! $demo->isEnabled())
            ->action(function (TestAssistantAction $test): void {
                try {
                    $test->handle($this->user());
                } catch (InvariantViolationException $exception) {
                    Notification::make()->danger()->title('The test did not succeed')->body(e($exception->getMessage()))->send();

                    return;
                }

                Notification::make()->success()->title('The assistant is ready')->body('The AI provider answered.')->send();
            });
    }

    /**
     * What the Assistant tab shows, read only while it is open.
     *
     * @return array<string, mixed>
     */
    private function assistantData(): array
    {
        $assistant = app(AssistantService::class);
        $user = $this->user();

        try {
            $driver = app(AssistantDrivers::class)->current();
        } catch (InvalidArgumentException $exception) {
            $misconfigured = $exception->getMessage();
        }

        return [
            'isOn' => $assistant->isOn(),
            'isConnected' => $assistant->isConnected(),
            'isAvailable' => $assistant->isAvailableTo($user),
            'driver' => $driver ?? null,
            'misconfigured' => $misconfigured ?? null,
            'month' => $user->allows(Ability::ManageSettings) ? app(AssistantUsageService::class)->thisMonth() : null,
            'money' => app(MoneyService::class),
            'atOnce' => ContinueAssistantAction::AT_ONCE,
            'keptHours' => AssistantConversation::KEPT_HOURS,
        ];
    }

    protected function getViewData(): array
    {
        $user = $this->user();
        $connections = app(AiConnectionsService::class);
        $settings = app(OrganizationSettingsService::class)->current();
        $managesSettings = $user->allows(Ability::ManageSettings);
        $firstConnectedAt = $connections->firstConnectedAt($user);
        $tools = $connections->tools($user);

        return [
            'tabs' => self::TABS,
            'clients' => self::CLIENTS,
            'serverUrl' => $connections->serverUrl(),
            'serverKey' => AiConnectionsService::SERVER_KEY,
            'firstConnectedAt' => $firstConnectedAt,
            'connectRefusal' => $connections->connectRefusal($user),
            'draftRefusal' => $connections->draftRefusal($user),
            'playbook' => $connections->playbook($user),
            'tools' => $tools,
            'readTools' => $tools->where('tier', McpTier::Read),
            'draftTools' => $tools->where('tier', McpTier::Draft),
            'withPeople' => DonorOsServer::ALWAYS_WITH_PEOPLE,
            'myConnections' => $connections->connections($user),
            'activity' => $connections->activity($user, everyone: $managesSettings),
            'titles' => $connections->titles(),
            'showsEveryone' => $managesSettings,
            'managesSettings' => $managesSettings,
            'enabled' => $settings->mcp_enabled,
            'readOnly' => $settings->mcp_read_only,
            'isDemo' => app(DemoMode::class)->isEnabled(),
            'assistant' => $this->tab === 'assistant' ? $this->assistantData() : null,
        ];
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    private function connectionName(array $arguments): string
    {
        $connection = app(AiConnectionsService::class)
            ->connections($this->user())
            ->first(fn ($connection): bool => $connection->kind === ($arguments['kind'] ?? null) && $connection->key === (string) ($arguments['key'] ?? ''));

        return $connection->name ?? 'this connection';
    }

    private function user(): User
    {
        $user = Filament::auth()->user();

        if (! $user instanceof User) {
            throw new AuthorizationException;
        }

        return $user;
    }
}
