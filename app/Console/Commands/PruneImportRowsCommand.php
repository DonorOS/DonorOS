<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\Imports\ClearImportRowsAction;
use App\Models\ImportRun;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Clears what a finished import read, once the import is older than its
 * rows are kept.
 */
#[Signature('donoros:prune-import-rows')]
#[Description('Clear what a finished import read from its rows, ninety days after it finished')]
final class PruneImportRowsCommand extends Command
{
    public function handle(ClearImportRowsAction $clear): int
    {
        $cleared = $clear->handle();

        $this->components->info(sprintf(
            'What %d %s read more than %d days ago was cleared.',
            $cleared,
            $cleared === 1 ? 'import' : 'imports',
            ImportRun::ROWS_KEPT_DAYS,
        ));

        return self::SUCCESS;
    }
}
