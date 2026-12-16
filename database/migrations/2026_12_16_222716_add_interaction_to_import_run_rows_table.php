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
     * A row of an import of notes names the note it matched or logged.
     * The link is let go when the note is deleted, as a row's other links
     * are: the row outlives the record it names.
     */
    public function up(): void
    {
        // SQLite adds a foreign key to a table it already has only as part of the column.
        if (Schema::getConnection()->getDriverName() === 'sqlite') {
            DB::statement('ALTER TABLE import_run_rows ADD COLUMN interaction_id integer REFERENCES interactions (id) ON DELETE SET NULL');
        } else {
            Schema::table('import_run_rows', function (Blueprint $table) {
                $table->foreignId('interaction_id')->nullable()->constrained()->nullOnDelete();
            });
        }

        Schema::table('import_run_rows', function (Blueprint $table) {
            $table->index('interaction_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('import_run_rows', function (Blueprint $table) {
            $table->dropIndex(['interaction_id']);
        });

        if (Schema::getConnection()->getDriverName() === 'sqlite') {
            Schema::table('import_run_rows', function (Blueprint $table) {
                $table->dropColumn('interaction_id');
            });
        } else {
            Schema::table('import_run_rows', function (Blueprint $table) {
                $table->dropConstrainedForeignId('interaction_id');
            });
        }
    }
};
