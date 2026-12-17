<?php

declare(strict_types=1);

namespace App\Contracts\Imports;

use App\Contracts\Imports\Data\SourcePage;
use App\Contracts\Payments\Data\ConnectionCheck;
use App\Contracts\Payments\Data\ConnectionSettings;
use App\Enums\ImportType;
use App\Exceptions\ImportSourceChangedException;
use App\Exceptions\ImportSourceUnavailableException;

/**
 * Another system that DonorOS reads records from (RFC 002, section 3).
 *
 * A source only reads. It hands over records a page at a time, each named
 * by the keys of the fields an import reads, and writes nothing: no model,
 * no action, no table of the core. The rows are staged, checked, shown to
 * a person, and imported by the core, through the actions the workspace
 * uses.
 *
 * It is registered by key with `ImportSourceManager::extend()`.
 */
interface ImportSource
{
    /**
     * The key the source is registered under. The identifiers of its
     * records are kept under `legacy_import:` and this key.
     */
    public function key(): string;

    /**
     * The name a person knows the system by.
     */
    public function label(): string;

    /**
     * The kinds of record the source holds. A migration imports them in
     * the core's order, whatever order they are given in.
     *
     * @return list<ImportType>
     */
    public function recordTypes(): array;

    /**
     * The fields its rows carry for a kind of record, by key.
     *
     * @return list<string>
     */
    public function fields(ImportType $type): array;

    /**
     * Whether the settings that connect it are present. Nothing is asked
     * of the other system.
     */
    public function isConnected(): bool;

    /**
     * Whether its credentials work, in words a person can act on. It never
     * throws.
     */
    public function testConnection(): ConnectionCheck;

    /**
     * The environment variables that connect it, by name.
     */
    public function connectionSettings(): ConnectionSettings;

    /**
     * The next records of one kind. A null cursor asks for the first page,
     * and a page with no cursor of its own is the last.
     *
     * @param  array<string, mixed>|null  $cursor  The cursor the page before gave, as it was given.
     *
     * @throws ImportSourceUnavailableException When the system cannot be reached, or was asked too often.
     * @throws ImportSourceChangedException When the records changed while they were read, so that what was handed over may be incomplete.
     */
    public function page(ImportType $type, ?array $cursor): SourcePage;
}
