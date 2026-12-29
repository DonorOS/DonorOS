<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\Users\UpdateTwoStepSignInAction;
use App\Exceptions\InvariantViolationException;
use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

use function Laravel\Prompts\text;

/**
 * Turns two-step sign-in off for one person, from the server. An admin
 * does this for anyone else under Team & Access. This is the way back in
 * for an admin who has lost their phone and their recovery codes, with no
 * other admin to ask.
 */
#[Signature('donoros:two-step-off {--email= : The address the person signs in with}')]
#[Description('Turn two-step sign-in off for someone who can no longer pass it')]
final class TurnOffTwoStepCommand extends Command
{
    public function handle(UpdateTwoStepSignInAction $twoStep): int
    {
        $email = (string) ($this->option('email') ?? text('Email', required: 'Enter the address the person signs in with.'));

        $user = User::query()->where('email', mb_strtolower(trim($email)))->first();

        if ($user === null) {
            $this->components->error("Nobody signs in with {$email}.");

            return self::FAILURE;
        }

        try {
            $twoStep->reset($user);
        } catch (InvariantViolationException $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->components->info("{$user->name} now signs in with a password alone, and can set two-step sign-in up again from Sign-in security.");

        return self::SUCCESS;
    }
}
