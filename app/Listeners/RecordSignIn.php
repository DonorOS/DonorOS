<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Actions\Users\RecordSignInAction;
use App\Models\User;
use Illuminate\Auth\Events\Login;

/**
 * Notes each sign-in on the user's account.
 */
final class RecordSignIn
{
    public function __construct(
        private readonly RecordSignInAction $record,
    ) {}

    public function handle(Login $event): void
    {
        if ($event->user instanceof User) {
            $this->record->handle($event->user);
        }
    }
}
