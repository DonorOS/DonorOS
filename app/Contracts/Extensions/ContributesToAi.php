<?php

declare(strict_types=1);

namespace App\Contracts\Extensions;

use App\Mcp\Tools\ExtensionTool;

/**
 * An extension that adds tools to AI connections (RFC 003), so that a
 * person's AI can answer from what the extension keeps.
 *
 * A tool of an extension reads. It is offered, checked, and recorded as a
 * tool of the core is, and whatever it writes to the database is undone
 * before it answers. Drafting, and everything that stays with people in
 * DonorOS, is not an extension's to offer.
 */
interface ContributesToAi
{
    /**
     * Each tool's name begins with the extension's slug and an
     * underscore: `event_tickets_list_registrations`.
     *
     * @return list<class-string<ExtensionTool>>
     */
    public function aiTools(): array;
}
