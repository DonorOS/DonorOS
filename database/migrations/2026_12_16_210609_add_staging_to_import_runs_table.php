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
     * A run whose rows are read from another system is staged a page at a
     * time. It keeps the cursor the source gave for the next page with the
     * rows of the page before, so that reading is carried on from where it
     * stopped, and it keeps when the last row arrived.
     */
    public function up(): void
    {
        Schema::table('import_runs', function (Blueprint $table) {
            $table->jsonb('source_cursor')->nullable();
            $table->timestampTz('staged_at')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('import_runs', function (Blueprint $table) {
            $table->dropColumn(['source_cursor', 'staged_at']);
        });
    }
};
