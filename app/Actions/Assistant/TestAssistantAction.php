<?php

declare(strict_types=1);

namespace App\Actions\Assistant;

use App\Enums\AssistantArea;
use App\Exceptions\AssistantUnavailableException;
use App\Exceptions\InvariantViolationException;
use App\Models\User;
use App\Services\Assistant\AssistantDrivers;
use App\Services\Assistant\Data\AssistantScreen;
use App\Services\Assistant\Data\ModelRequest;
use App\Services\Assistant\Data\PersonSaid;
use App\Services\Assistant\Data\ToolSpec;
use App\Services\Demo\DemoMode;

/**
 * Asks the AI provider one short question, so that an admin knows the key
 * and the model work before anyone relies on them. It sends nothing about
 * the organization or its donors, and may be done while the assistant is
 * off.
 *
 * It offers a tool, because a model that cannot be offered one cannot look
 * anything up, and its provider refuses here instead of in front of staff.
 */
final class TestAssistantAction
{
    public function __construct(
        private readonly AssistantDrivers $drivers,
        private readonly RecordAssistantUsageAction $record,
        private readonly DemoMode $demo,
    ) {}

    /**
     * @throws InvariantViolationException With what went wrong.
     */
    public function handle(User $user): void
    {
        if ($this->demo->isEnabled()) {
            throw new InvariantViolationException('On the public demo, no AI provider is asked.');
        }

        $driver = $this->drivers->current();

        if (! $driver->isConnected()) {
            throw new InvariantViolationException("{$driver->label()} is not connected yet. Set its variables on the server first.");
        }

        try {
            $reply = $driver->respond(new ModelRequest(
                instructions: 'This is a test of a connection. Answer in one word.',
                tools: [new ToolSpec('get_status', 'The status of the connection.', ['type' => 'object', 'properties' => (object) []])],
                transcript: [new PersonSaid('Answer with the word "ready".', 'No tool is needed.')],
                screen: new AssistantScreen(AssistantArea::Overview, 'AI Connections'),
            ));
        } catch (AssistantUnavailableException $exception) {
            throw new InvariantViolationException($exception->getMessage(), previous: $exception);
        }

        $this->record->handle($user, $driver, AssistantArea::Overview, $reply->usage);

        if ($reply->text === '' && $reply->calls === []) {
            throw new InvariantViolationException("{$driver->label()} answered with nothing. Try again, or another model.");
        }
    }
}
