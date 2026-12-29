<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\Assistant\PruneAssistantAction;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Removes conversations with the assistant a day after they were last used.
 */
#[Signature('donoros:assistant-prune')]
#[Description('Remove conversations with the assistant that nobody has returned to for a day')]
final class PruneAssistantCommand extends Command
{
    public function handle(PruneAssistantAction $prune): int
    {
        $removed = $prune->handle();

        $this->components->info(sprintf(
            '%d %s removed, and %d old usage %s.',
            $removed['conversations'],
            $removed['conversations'] === 1 ? 'conversation' : 'conversations',
            $removed['usage'],
            $removed['usage'] === 1 ? 'entry' : 'entries',
        ));

        return self::SUCCESS;
    }
}
