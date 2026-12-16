<?php

declare(strict_types=1);

namespace App\Filament\Concerns;

use App\Actions\Interactions\CompleteTaskAction;
use App\Actions\Interactions\ReopenTaskAction;
use App\Enums\Ability;
use App\Models\Interaction;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Livewire\Attributes\On;

/**
 * Completing a task on a page that lists open ones. The notice names the task
 * and the person it concerns, and offers to undo it for as long as it shows.
 *
 * @phpstan-require-extends Page
 */
trait CompletesTasks
{
    use ReportsInvariantViolations;

    public function completeTaskAction(): Action
    {
        return Action::make('completeTask')
            ->authorize(Ability::ManageConstituents)
            ->label('Complete')
            ->icon(Heroicon::OutlinedCheckCircle)
            ->link()
            ->size('sm')
            ->action(function (array $arguments, Action $action, CompleteTaskAction $complete): void {
                $task = $this->attempt($action, fn (): Interaction => $complete->handle($this->taskFrom($arguments)));

                $this->taskChanged();

                Notification::make()
                    ->success()
                    ->title('Task completed')
                    ->body($this->describeTask($task))
                    ->seconds(10)
                    ->actions([
                        Action::make('undoCompleteTask')
                            ->label('Undo')
                            ->link()
                            ->dispatch('undo-complete-task', ['task' => $task->id])
                            ->close(),
                    ])
                    ->send();
            });
    }

    /**
     * Reached only from the Undo of a completed task's notice.
     */
    public function reopenTaskAction(): Action
    {
        return Action::make('reopenTask')
            ->authorize(Ability::ManageConstituents)
            ->action(function (array $arguments, Action $action, ReopenTaskAction $reopen): void {
                $task = $this->attempt($action, fn (): Interaction => $reopen->handle($this->taskFrom($arguments)));

                $this->taskChanged();

                Notification::make()->success()->title('Task reopened')->body($this->describeTask($task))->send();
            });
    }

    #[On('undo-complete-task')]
    public function undoCompleteTask(int $task): void
    {
        $this->mountAction('reopenTask', ['task' => $task]);
    }

    /**
     * Called once a task has been completed or reopened.
     */
    protected function taskChanged(): void {}

    /**
     * @param  array<string, mixed>  $arguments
     */
    private function taskFrom(array $arguments): Interaction
    {
        return Interaction::query()->whereKey($arguments['task'] ?? null)->firstOrFail();
    }

    /**
     * The task's subject and whom it concerns: "Send a renewal letter · Grace
     * Vance". A notice reads its body as HTML, so the words are escaped to
     * show as they were typed.
     */
    private function describeTask(Interaction $task): ?string
    {
        $task->loadMissing(['constituent', 'household', 'gift.donor']);

        $description = implode(' · ', array_filter([
            $task->subject,
            $task->constituent->display_name ?? $task->household->name ?? $task->gift->donor->display_name ?? null,
        ]));

        return $description === '' ? null : e($description);
    }
}
