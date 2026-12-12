<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\Users\CreateUserAction;
use App\Enums\UserRole;
use App\Exceptions\InvariantViolationException;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;

use function Laravel\Prompts\password;
use function Laravel\Prompts\text;

/**
 * Creates an admin from the server. Setup and invitations cover every
 * ordinary case. This is the way back in when no admin can sign in.
 */
#[Signature('donoros:admin {--name= : The person\'s name} {--email= : The address they will sign in with}')]
#[Description('Create an admin account, for an installation that no admin can sign in to')]
final class CreateAdminCommand extends Command
{
    public function handle(CreateUserAction $create): int
    {
        $name = $this->option('name') ?? text('Name', required: 'Enter the person\'s name.');
        $email = $this->option('email') ?? text('Email', required: 'Enter the address they will sign in with.');
        $password = password('Password', required: 'Choose a password.', validate: $this->passwordProblem(...));

        try {
            $admin = $create->handle((string) $name, (string) $email, UserRole::Admin, $password);
        } catch (InvariantViolationException $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->components->info("{$admin->name} can now sign in as an admin with {$admin->email}.");

        return self::SUCCESS;
    }

    /**
     * Why a password will not do, or null when it will.
     */
    private function passwordProblem(string $password): ?string
    {
        return Validator::make(['password' => $password], ['password' => Password::defaults()])->errors()->first('password') ?: null;
    }
}
