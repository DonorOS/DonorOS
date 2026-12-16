<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * A migration is the records of another system, brought over in one
     * piece: a run for each kind of record, read from one source and
     * imported in order, after one dry run across them all.
     */
    public function up(): void
    {
        Schema::create('import_migrations', function (Blueprint $table) {
            $table->id();
            $table->string('source', 32);
            $table->enum('status', ['checking', 'ready', 'importing', 'finished', 'failed', 'canceled'])->default('checking');
            $table->jsonb('options')->default('{}');
            $table->text('failure_reason')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('started_at')->nullable();
            $table->timestampTz('finished_at')->nullable();
            $table->timestampsTz();

            $table->index('created_by');
        });

        // One migration from a source is under way at a time, whoever starts the second.
        DB::statement("CREATE UNIQUE INDEX import_migrations_one_open_per_source ON import_migrations (source) WHERE status NOT IN ('finished', 'canceled')");

        // SQLite adds a foreign key to a table it already has only as part of the column.
        if (Schema::getConnection()->getDriverName() === 'sqlite') {
            DB::statement('ALTER TABLE import_runs ADD COLUMN import_migration_id integer REFERENCES import_migrations (id) ON DELETE RESTRICT');
        } else {
            Schema::table('import_runs', function (Blueprint $table) {
                $table->foreignId('import_migration_id')->nullable()->constrained()->restrictOnDelete();
            });
        }

        Schema::table('import_runs', function (Blueprint $table) {
            $table->smallInteger('position')->nullable();
            $table->index(['import_migration_id', 'position']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('import_runs', function (Blueprint $table) {
            $table->dropIndex(['import_migration_id', 'position']);
            $table->dropColumn('position');
        });

        if (Schema::getConnection()->getDriverName() === 'sqlite') {
            Schema::table('import_runs', function (Blueprint $table) {
                $table->dropColumn('import_migration_id');
            });
        } else {
            Schema::table('import_runs', function (Blueprint $table) {
                $table->dropConstrainedForeignId('import_migration_id');
            });
        }

        Schema::dropIfExists('import_migrations');
    }
};
