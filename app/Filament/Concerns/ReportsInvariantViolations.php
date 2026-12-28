<?php

declare(strict_types=1);

namespace App\Filament\Concerns;

use App\Exceptions\InvariantViolationException;
use Closure;
use Filament\Actions\Action;
use Filament\Notifications\Notification;

/**
 * Runs the work of a Filament action and, when a business rule refuses it,
 * shows the reason and keeps the modal open.
 */
trait ReportsInvariantViolations
{
    /**
     * @template TResult
     *
     * @param  Closure(): TResult  $work
     * @return TResult
     */
    protected function attempt(Action $action, Closure $work): mixed
    {
        try {
            return $work();
        } catch (InvariantViolationException $exception) {
            $this->refuse($exception);

            $action->halt();

            throw $exception;
        }
    }

    /**
     * Show a refused rule where there is no action modal to keep open.
     */
    protected function refuse(InvariantViolationException $exception): void
    {
        Notification::make()
            ->danger()
            ->title('That could not be saved')
            ->body(e($exception->getMessage()))
            ->send();
    }
}
