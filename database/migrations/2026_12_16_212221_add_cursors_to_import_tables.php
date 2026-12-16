<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * What lets the check and the import of a long run cost the same for
     * each slice, however many rows came before it:
     *
     * - a run keeps the last row its check or its import has passed, and
     *   the next slice is read from there by the index on the row number;
     * - a row keeps the legacy identifier the check read from it, so that
     *   the rows that name it are found by an index;
     * - what makes a row the same as another row of its run is kept, as a
     *   hash, while the check goes on, so that a later row finds an
     *   earlier one without the rows between being read again.
     */
    public function up(): void
    {
        Schema::table('import_runs', function (Blueprint $table) {
            $table->integer('row_cursor')->default(0);
        });

        Schema::table('import_run_rows', function (Blueprint $table) {
            $table->string('source_id', 191)->nullable();
            $table->index(['import_run_id', 'source_id']);
        });

        Schema::create('import_run_row_keys', function (Blueprint $table) {
            $table->id();
            $table->foreignId('import_run_id')->constrained()->cascadeOnDelete();
            $table->char('key', 64);
            $table->integer('row_number');

            $table->unique(['import_run_id', 'key']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('import_run_row_keys');

        Schema::table('import_run_rows', function (Blueprint $table) {
            $table->dropIndex(['import_run_id', 'source_id']);
            $table->dropColumn('source_id');
        });

        Schema::table('import_runs', function (Blueprint $table) {
            $table->dropColumn('row_cursor');
        });
    }
};
