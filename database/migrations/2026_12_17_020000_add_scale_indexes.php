<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * The searches of the workspace, each on the column as Filament's search,
     * `LiteralSearchService`, and `WorkspaceSearchService` compare it:
     * lowercased text, and a receipt number as text. A column that most rows leave
     * empty is indexed only where it holds a value.
     *
     * @var array<string, array{table: string, expression: string, where: ?string}>
     */
    private const array TRIGRAM_INDEXES = [
        'constituents_display_name_trigram_index' => ['table' => 'constituents', 'expression' => 'lower(display_name)', 'where' => null],
        'constituents_sort_name_trigram_index' => ['table' => 'constituents', 'expression' => 'lower(sort_name)', 'where' => null],
        'email_addresses_email_trigram_index' => ['table' => 'email_addresses', 'expression' => 'lower(email)', 'where' => null],
        'households_name_trigram_index' => ['table' => 'households', 'expression' => 'lower(name)', 'where' => null],
        'gifts_check_number_trigram_index' => ['table' => 'gifts', 'expression' => 'lower(check_number)', 'where' => 'check_number IS NOT NULL'],
        'gifts_processor_payment_id_trigram_index' => ['table' => 'gifts', 'expression' => 'lower(processor_payment_id)', 'where' => 'processor_payment_id IS NOT NULL'],
        'receipts_receipt_number_trigram_index' => ['table' => 'receipts', 'expression' => '(receipt_number::text)', 'where' => null],
        'external_references_external_id_trigram_index' => ['table' => 'external_references', 'expression' => 'lower(external_id)', 'where' => null],
    ];

    /**
     * Whether a gift still stands depends on its posted reversals and their
     * amounts. This index holds only those, a small share of the ledger, so
     * the question is answered from the index alone, for one donor's gifts
     * as for all of them.
     */
    private const string POSTED_REVERSALS_INDEX = 'gifts_posted_reversals_index';

    /**
     * Run the migrations.
     *
     * Searching for text inside a name, an email address, or a number on a
     * gift reads every row unless the column has a trigram index, which
     * PostgreSQL's `pg_trgm` extension provides. It ships with PostgreSQL
     * and is trusted, so the owner of the database can add it. SQLite has
     * neither kind of index here, and its databases are small.
     *
     * @throws RuntimeException When PostgreSQL does not offer `pg_trgm`.
     */
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        $this->requireTrigrams();

        DB::statement(sprintf(
            "CREATE INDEX %s ON gifts (reverses_gift_id) INCLUDE (amount_cents) WHERE status = 'posted' AND reverses_gift_id IS NOT NULL",
            self::POSTED_REVERSALS_INDEX,
        ));

        foreach (self::TRIGRAM_INDEXES as $index => $definition) {
            DB::statement(sprintf(
                'CREATE INDEX %s ON %s USING gin (%s gin_trgm_ops)%s',
                $index,
                $definition['table'],
                $definition['expression'],
                $definition['where'] === null ? '' : ' WHERE '.$definition['where'],
            ));
        }
    }

    /**
     * Reverse the migrations. The extension stays, as another database
     * object may have come to use it.
     */
    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        foreach ([self::POSTED_REVERSALS_INDEX, ...array_keys(self::TRIGRAM_INDEXES)] as $index) {
            DB::statement("DROP INDEX IF EXISTS {$index}");
        }
    }

    /**
     * @throws RuntimeException When the extension is missing or cannot be added.
     */
    private function requireTrigrams(): void
    {
        if (DB::table('pg_available_extensions')->where('name', 'pg_trgm')->doesntExist()) {
            throw new RuntimeException(
                'DonorOS 1.2 needs the PostgreSQL extension pg_trgm, which this server does not offer. '
                .'It ships with PostgreSQL 16 in the postgresql-contrib package and in the official Docker image. '
                .'Install it, then run the migrations again. See docs/self-hosting.md.',
            );
        }

        try {
            DB::statement('CREATE EXTENSION IF NOT EXISTS pg_trgm');
        } catch (QueryException $exception) {
            throw new RuntimeException(
                'DonorOS 1.2 needs the PostgreSQL extension pg_trgm, and the database user could not add it. '
                .'Ask the owner of the database to run CREATE EXTENSION pg_trgm in the DonorOS database, then run the migrations again. '
                .'See docs/self-hosting.md.',
                previous: $exception,
            );
        }
    }
};
