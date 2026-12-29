<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    /**
     * The current password being used by the factory.
     */
    protected static ?string $password;

    /**
     * Define the model's default state: an admin, so a test that is not
     * about roles can do anything.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'email_verified_at' => now(),
            'password' => static::$password ??= Hash::make('password'),
            'remember_token' => Str::random(10),
            'role' => UserRole::Admin,
        ];
    }

    public function role(UserRole $role): static
    {
        return $this->state(['role' => $role]);
    }

    public function development(): static
    {
        return $this->role(UserRole::Development);
    }

    public function finance(): static
    {
        return $this->role(UserRole::Finance);
    }

    public function viewer(): static
    {
        return $this->role(UserRole::Viewer);
    }

    /**
     * Invited, and yet to choose a password.
     */
    public function invited(): static
    {
        return $this->state(fn (): array => [
            'invited_at' => now(),
            'email_verified_at' => null,
            'password' => Hash::make(Str::random(40)),
        ]);
    }

    public function deactivated(): static
    {
        return $this->state(fn (): array => ['deactivated_at' => now()]);
    }

    /**
     * With two-step sign-in through an authenticator app that holds the
     * given secret.
     */
    public function withAuthenticatorApp(string $secret = 'JBSWY3DPEHPK3PXP'): static
    {
        return $this->state(['app_authentication_secret' => $secret]);
    }

    /**
     * With two-step sign-in through a code sent by email.
     */
    public function withEmailCodes(): static
    {
        return $this->state(['has_email_authentication' => true]);
    }

    /**
     * Indicate that the model's email address should be unverified.
     */
    public function unverified(): static
    {
        return $this->state(fn (array $attributes) => [
            'email_verified_at' => null,
        ]);
    }
}
