<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Enums\Ability;
use App\Enums\McpTier;
use App\Mcp\Concerns\PresentsRecords;
use Illuminate\Support\Facades\DB;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;

/**
 * A tool an extension adds to AI connections (RFC 002, section 3).
 *
 * It is a tool of the DonorOS server in every other way: offered only to
 * a connection that may read and to a person who holds what it asks for,
 * checked again before it runs, and recorded in the activity log.
 *
 * It only reads. Its work is in `read()`, and whatever that writes to the
 * database is undone before the answer is sent. Answer as the core's tools
 * do: at most 50 rows a page, every amount through `money()`, and text a
 * person typed through `untrusted()`.
 */
abstract class ExtensionTool extends DonorOsTool
{
    use PresentsRecords;

    final public function tier(): McpTier
    {
        return McpTier::Read;
    }

    /**
     * What a person must hold to be offered the tool: abilities of the
     * core, and the names of abilities the extension declares.
     *
     * @return list<Ability|string>
     */
    public function abilities(): array
    {
        return [];
    }

    /**
     * The arguments kept in the activity log as they were given. Every
     * other argument is kept only as a marker of its type and size, so
     * list none that could hold a name, a contact detail, or a note.
     *
     * @return list<string>
     */
    public function keptArguments(): array
    {
        return [];
    }

    final protected function answer(Request $request): Response|ResponseFactory
    {
        $connection = DB::connection();
        $level = $connection->transactionLevel();

        $connection->beginTransaction();

        try {
            return $this->read($request);
        } finally {
            // A tool that reads leaves the database as it found it.
            if ($connection->transactionLevel() > $level) {
                $connection->rollBack($level);
            }
        }
    }

    abstract protected function read(Request $request): Response|ResponseFactory;
}
