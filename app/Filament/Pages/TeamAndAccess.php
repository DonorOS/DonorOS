<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Actions\Users\ChangeUserRoleAction;
use App\Actions\Users\DeactivateUserAction;
use App\Actions\Users\InviteUserAction;
use App\Enums\Ability;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Filament\Concerns\HasSettingsSubNavigation;
use App\Filament\Concerns\ReportsInvariantViolations;
use App\Filament\Concerns\RequiresAbility;
use App\Models\User;
use App\Services\Demo\DemoMode;
use App\Services\Users\InvitationLinkService;
use Filament\Actions\Action;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;

/**
 * Who has an account, and what each of them may do. An admin invites
 * people, changes their roles, and deactivates them here. One admin who can
 * sign in always remains.
 */
final class TeamAndAccess extends Page implements HasTable
{
    use HasSettingsSubNavigation;
    use InteractsWithTable;
    use ReportsInvariantViolations;
    use RequiresAbility;

    protected static ?string $title = 'Team & Access';

    protected static ?string $slug = 'settings/team';

    protected static bool $shouldRegisterNavigation = false;

    protected string $view = 'filament.app.team';

    protected static function ability(): Ability
    {
        return Ability::ManageTeam;
    }

    public function getSubheading(): string
    {
        return 'Everyone with an account, and what their role lets them do.';
    }

    /**
     * @return array<string, string>
     */
    public function getBreadcrumbs(): array
    {
        return [
            Settings::getUrl() => 'Settings',
            '#' => 'Team & Access',
        ];
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn (): Builder => User::query())
            ->columns([
                TextColumn::make('name')
                    ->weight('medium')
                    ->description(fn (User $record, DemoMode $demo): string => $demo->protects($record)
                        ? "{$record->email} · Demo account, which stays as it is"
                        : $record->email)
                    ->searchable(['name', 'email'])
                    ->sortable(),
                TextColumn::make('role')
                    ->badge()
                    ->sortable(),
                TextColumn::make('status')
                    ->state(fn (User $record): UserStatus => $record->status())
                    ->badge(),
                TextColumn::make('last_login_at')
                    ->label('Last sign-in')
                    ->since()
                    ->dateTimeTooltip()
                    ->placeholder('Never')
                    ->sortable(),
            ])
            ->recordActions([
                Action::make('changeRole')
                    ->label('Change role')
                    ->icon(Heroicon::OutlinedKey)
                    ->color('gray')
                    ->visible(fn (User $record, DemoMode $demo): bool => $record->isActive() && ! $demo->protects($record))
                    ->modalWidth(Width::Large)
                    ->modalHeading(fn (User $record): string => "Change {$record->name}'s role")
                    ->modalSubmitActionLabel('Save role')
                    ->fillForm(fn (User $record): array => ['role' => $record->role])
                    ->schema([self::roleField()])
                    ->action(function (User $record, array $data, Action $action, ChangeUserRoleAction $change): void {
                        $user = $this->attempt($action, fn (): User => $change->handle($record, self::role($data['role'])));

                        Notification::make()->success()->title(e("{$user->name} is now {$user->role->getLabel()}"))->send();
                    }),
                Action::make('invitationLink')
                    ->label('Invitation link')
                    ->icon(Heroicon::OutlinedLink)
                    ->color('gray')
                    ->visible(fn (User $record): bool => $record->status() === UserStatus::Invited)
                    ->modalWidth(Width::Large)
                    ->modalHeading(fn (User $record): string => "Invitation for {$record->name}")
                    ->modalDescription('Anyone with this link can choose the password for this account. Send it only to the person it is for.')
                    ->modalContent(fn (User $record, InvitationLinkService $links): View => view('filament.app.team.invitation-link', [
                        'url' => $links->for($record),
                        'expires' => $links->expiresAt($record),
                    ]))
                    ->modalSubmitActionLabel('Email it again')
                    ->action(function (User $record, Action $action, InviteUserAction $invite): void {
                        $user = $this->attempt($action, fn (): User => $invite->resend($record));

                        Notification::make()->success()->title(e("Invitation sent to {$user->email}"))->send();
                    }),
                Action::make('deactivate')
                    ->icon(Heroicon::OutlinedNoSymbol)
                    ->color('gray')
                    ->visible(fn (User $record, DemoMode $demo): bool => $record->isActive() && ! $demo->protects($record))
                    ->requiresConfirmation()
                    ->modalHeading(fn (User $record): string => "Deactivate {$record->name}?")
                    ->modalDescription('They will no longer be able to sign in. Their name stays on everything they recorded, and you can reactivate them at any time.')
                    ->modalSubmitActionLabel('Deactivate')
                    ->action(function (User $record, Action $action, DeactivateUserAction $access): void {
                        $user = $this->attempt($action, fn (): User => $access->deactivate($record));

                        Notification::make()->success()->title(e("{$user->name} can no longer sign in"))->send();
                    }),
                Action::make('reactivate')
                    ->icon(Heroicon::OutlinedArrowUturnLeft)
                    ->color('gray')
                    ->visible(fn (User $record): bool => ! $record->isActive())
                    ->action(function (User $record, DeactivateUserAction $access): void {
                        $user = $access->reactivate($record);

                        Notification::make()->success()->title(e("{$user->name} can sign in again"))->send();
                    }),
            ])
            ->defaultSort('name')
            ->paginated([25, 50]);
    }

    /**
     * @return list<Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('invite')
                ->label('Invite someone')
                ->icon(Heroicon::Plus)
                ->modalWidth(Width::Large)
                ->modalHeading('Invite someone')
                ->modalDescription('They are emailed a link to choose their password. You can also copy the link from this page.')
                ->modalSubmitActionLabel('Send invitation')
                ->schema([
                    TextInput::make('name')
                        ->required()
                        ->maxLength(255),
                    TextInput::make('email')
                        ->email()
                        ->required()
                        ->maxLength(255),
                    self::roleField()->default(UserRole::Viewer),
                ])
                ->action(function (array $data, Action $action, InviteUserAction $invite): void {
                    $user = $this->attempt($action, fn (): User => $invite->handle(
                        (string) $data['name'],
                        (string) $data['email'],
                        self::role($data['role']),
                    ));

                    Notification::make()
                        ->success()
                        ->title(e("Invitation sent to {$user->email}"))
                        ->body('If it does not arrive, copy the invitation link from the list and send it yourself.')
                        ->send();
                }),
        ];
    }

    private static function roleField(): Radio
    {
        return Radio::make('role')
            ->options(UserRole::class)
            ->required();
    }

    private static function role(mixed $value): UserRole
    {
        return $value instanceof UserRole ? $value : UserRole::from((string) $value);
    }
}
