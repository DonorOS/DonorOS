<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Actions\Organization\RequireTwoStepSignInAction;
use App\Actions\Users\ChangeUserRoleAction;
use App\Actions\Users\DeactivateUserAction;
use App\Actions\Users\InviteUserAction;
use App\Actions\Users\UpdateTwoStepSignInAction;
use App\Enums\Ability;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Filament\Concerns\HasSettingsSubNavigation;
use App\Filament\Concerns\ReportsInvariantViolations;
use App\Filament\Concerns\RequiresAbility;
use App\Models\OrganizationSetting;
use App\Models\User;
use App\Services\Auth\TwoStepSignIn;
use App\Services\Demo\DemoMode;
use App\Services\Mail\OutgoingMail;
use App\Services\Users\InvitationLinkService;
use Filament\Actions\Action;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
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
 * sign in always remains. The page also shows who uses two-step sign-in,
 * sets whether everyone must, and turns it off for someone who has lost
 * their phone.
 */
final class TeamAndAccess extends Page implements HasTable
{
    use HasSettingsSubNavigation;
    use InteractsWithTable;
    use ReportsInvariantViolations;
    use RequiresAbility;

    /**
     * What an admin is told when an invitation is made and no email goes out.
     */
    private const string NOTHING_EMAILED = 'DonorOS is not set up to send email, so nothing was emailed. Copy the invitation link from the list and send it yourself.';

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
                TextColumn::make('two_step_sign_in')
                    ->label('Two-step sign-in')
                    ->state(fn (User $record, TwoStepSignIn $twoStep): string => match (true) {
                        $twoStep->usesApp($record) => 'Authenticator app',
                        $twoStep->usesEmail($record) => 'Code by email',
                        default => 'Off',
                    })
                    ->badge()
                    ->color(fn (User $record, TwoStepSignIn $twoStep): string => $twoStep->isOnFor($record) ? 'success' : 'gray')
                    ->visible(fn (TwoStepSignIn $twoStep): bool => $twoStep->isOffered()),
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
                    ->modalSubmitActionLabel(fn (): string => self::emailsInvitations() ? 'Email it again' : 'Renew the link')
                    ->action(function (User $record, Action $action, InviteUserAction $invite): void {
                        $user = $this->attempt($action, fn (): User => $invite->resend($record));

                        self::emailsInvitations()
                            ? Notification::make()->success()->title(e("Invitation sent to {$user->email}"))->send()
                            : Notification::make()
                                ->success()
                                ->title(e("Invitation link renewed for {$user->name}"))
                                ->body(self::NOTHING_EMAILED)
                                ->send();
                    }),
                Action::make('turnOffTwoStep')
                    ->label('Turn off two-step sign-in')
                    ->icon(Heroicon::OutlinedDevicePhoneMobile)
                    ->color('gray')
                    ->visible(fn (User $record, DemoMode $demo, TwoStepSignIn $twoStep): bool => $twoStep->isOnFor($record) && ! $demo->protects($record))
                    ->requiresConfirmation()
                    ->modalHeading(fn (User $record): string => "Turn off two-step sign-in for {$record->name}?")
                    ->modalDescription('For someone who has lost their phone and their recovery codes. They sign in with their password alone, and set it up again from Sign-in security. Make sure the request is really theirs.')
                    ->modalSubmitActionLabel('Turn it off')
                    ->action(function (User $record, Action $action, UpdateTwoStepSignInAction $twoStep): void {
                        $user = $this->attempt($action, fn (): User => $twoStep->reset($record));

                        Notification::make()->success()->title(e("{$user->name} now signs in with a password alone"))->send();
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
            Action::make('twoStepRule')
                ->label('Two-step sign-in')
                ->icon(Heroicon::OutlinedShieldCheck)
                ->color('gray')
                ->visible(fn (TwoStepSignIn $twoStep): bool => $twoStep->isOffered())
                ->modalWidth(Width::Large)
                ->modalHeading('Two-step sign-in')
                ->modalDescription('After a password, DonorOS asks for a six-digit code from the person\'s authenticator app or from an email. Each person can turn it on for themselves under Sign-in security, in the menu beside their name.')
                ->modalSubmitActionLabel('Save')
                ->fillForm(fn (TwoStepSignIn $twoStep): array => ['required' => $twoStep->isRequired()])
                ->schema([
                    Toggle::make('required')
                        ->label('Ask it of everyone')
                        ->helperText('Nobody is signed out. Each person who has not set it up is asked to when they next open DonorOS, and goes on once they have.'),
                ])
                ->action(function (array $data, Action $action, RequireTwoStepSignInAction $rule): void {
                    $settings = $this->attempt($action, fn (): OrganizationSetting => $rule->handle((bool) $data['required']));

                    $settings->requires_two_step_sign_in
                        ? Notification::make()->success()->title('Everyone is now asked to use two-step sign-in')->send()
                        : Notification::make()->success()->title('Two-step sign-in is each person\'s choice')->send();
                }),
            Action::make('invite')
                ->label('Invite someone')
                ->icon(Heroicon::Plus)
                ->modalWidth(Width::Large)
                ->modalHeading('Invite someone')
                ->modalDescription(fn (): string => self::emailsInvitations()
                    ? 'They are emailed a link to choose their password. You can also copy the link from this page.'
                    : 'They choose their password through a link. DonorOS is not set up to send email, so nothing is emailed: copy the link from this page and send it yourself.')
                ->modalSubmitActionLabel(fn (): string => self::emailsInvitations() ? 'Send invitation' : 'Create invitation')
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

                    self::emailsInvitations()
                        ? Notification::make()
                            ->success()
                            ->title(e("Invitation sent to {$user->email}"))
                            ->body('If it does not arrive, copy the invitation link from the list and send it yourself.')
                            ->send()
                        : Notification::make()
                            ->success()
                            ->title(e("Invitation ready for {$user->name}"))
                            ->body(self::NOTHING_EMAILED)
                            ->send();
                }),
        ];
    }

    /**
     * Whether an invitation reaches the person by email. Until the
     * installation has a mail provider the message is only written to the
     * server's log, and the page says that nothing was emailed. A public
     * demo holds the message back and says so itself.
     */
    private static function emailsInvitations(): bool
    {
        return app(OutgoingMail::class)->isSetUp() || app(DemoMode::class)->isEnabled();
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
