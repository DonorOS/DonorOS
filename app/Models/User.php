<?php

declare(strict_types=1);

namespace App\Models;

use App\Actions\Users\UpdateTwoStepSignInAction;
use App\Enums\Ability;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use Database\Factories\UserFactory;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthentication;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthenticationRecovery;
use Filament\Auth\MultiFactor\Email\Contracts\HasEmailAuthentication;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Laravel\Passport\Contracts\OAuthenticatable;
use Laravel\Passport\HasApiTokens;
use SensitiveParameter;

/**
 * A member of staff, or a board member, with an account in the workspace.
 *
 * There is no public registration: the first account is made by the setup
 * wizard and the rest are invited by an admin. A user's role decides what
 * they may do, and is changed only by the actions in `App\Actions\Users`.
 *
 * An AI connection acts as the user who approved it, through an OAuth or
 * personal access token (RFC 003). Its tokens are made and revoked only by
 * the actions in `App\Actions\Mcp`.
 *
 * @property int $id
 * @property string $name
 * @property string $email
 * @property UserRole $role
 * @property Carbon|null $invited_at Set while an invitation is waiting for the user to choose a password.
 * @property Carbon|null $deactivated_at
 * @property Carbon|null $last_login_at
 * @property Carbon|null $email_verified_at
 * @property string|null $app_authentication_secret What the person's authenticator app shares with DonorOS, stored encrypted.
 * @property list<string>|null $app_authentication_recovery_codes The hash of each recovery code not yet used, stored encrypted.
 * @property bool $has_email_authentication Whether a code is emailed to the person when they sign in.
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['name', 'email', 'password'])]
#[Hidden(['password', 'remember_token', 'app_authentication_secret', 'app_authentication_recovery_codes'])]
class User extends Authenticatable implements FilamentUser, HasAppAuthentication, HasAppAuthenticationRecovery, HasEmailAuthentication, OAuthenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable;

    /** @var array<string, mixed> */
    protected $attributes = [
        'role' => 'viewer',
    ];

    /**
     * A deactivated user keeps their account and their name on what they
     * recorded, and can no longer sign in.
     */
    public function canAccessPanel(Panel $panel): bool
    {
        return $this->isActive();
    }

    /**
     * Whether the user may do something. Someone deactivated may do nothing.
     */
    public function allows(Ability $ability): bool
    {
        return $this->isActive() && $this->role->allows($ability);
    }

    /**
     * Two-step sign-in, as the sign-in page reads and saves it. Each save
     * goes through `UpdateTwoStepSignInAction`, as every change to a user
     * goes through an action.
     */
    public function getAppAuthenticationSecret(): ?string
    {
        return $this->app_authentication_secret;
    }

    public function saveAppAuthenticationSecret(#[SensitiveParameter] ?string $secret): void
    {
        app(UpdateTwoStepSignInAction::class)->saveAppSecret($this, $secret);
    }

    /**
     * The name an authenticator app lists the account under.
     */
    public function getAppAuthenticationHolderName(): string
    {
        return $this->email;
    }

    /**
     * @return list<string>|null
     */
    public function getAppAuthenticationRecoveryCodes(): ?array
    {
        return $this->app_authentication_recovery_codes;
    }

    /**
     * @param  array<string>|null  $codes
     */
    public function saveAppAuthenticationRecoveryCodes(#[SensitiveParameter] ?array $codes): void
    {
        app(UpdateTwoStepSignInAction::class)->saveRecoveryCodes($this, $codes === null ? null : array_values($codes));
    }

    public function hasEmailAuthentication(): bool
    {
        return (bool) $this->has_email_authentication;
    }

    public function toggleEmailAuthentication(bool $condition): void
    {
        app(UpdateTwoStepSignInAction::class)->emailCodes($this, $condition);
    }

    public function isActive(): bool
    {
        return $this->deactivated_at === null;
    }

    public function isAdmin(): bool
    {
        return $this->role === UserRole::Admin;
    }

    public function status(): UserStatus
    {
        return match (true) {
            ! $this->isActive() => UserStatus::Deactivated,
            $this->invited_at !== null => UserStatus::Invited,
            default => UserStatus::Active,
        };
    }

    /**
     * @param  Builder<static>  $query
     */
    #[Scope]
    protected function active(Builder $query): void
    {
        $query->whereNull($this->qualifyColumn('deactivated_at'));
    }

    /**
     * Users who can sign in: active, and past their invitation.
     *
     * @param  Builder<static>  $query
     */
    #[Scope]
    protected function ableToSignIn(Builder $query): void
    {
        self::constrainToSignIn($query);
    }

    /**
     * Admins who can sign in. There is always at least one.
     *
     * @param  Builder<static>  $query
     */
    #[Scope]
    protected function activeAdmins(Builder $query): void
    {
        $query
            ->ableToSignIn()
            ->where($this->qualifyColumn('role'), UserRole::Admin);
    }

    /**
     * Narrow a query for users to those who can sign in. The password
     * broker hands over a query of its own, which carries no scopes.
     *
     * @param  Builder<covariant Model>  $query
     */
    public static function constrainToSignIn(Builder $query): void
    {
        $query->whereNull('deactivated_at')->whereNull('invited_at');
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'role' => UserRole::class,
            'invited_at' => 'datetime',
            'deactivated_at' => 'datetime',
            'last_login_at' => 'datetime',
            'app_authentication_secret' => 'encrypted',
            'app_authentication_recovery_codes' => 'encrypted:array',
            'has_email_authentication' => 'boolean',
        ];
    }
}
