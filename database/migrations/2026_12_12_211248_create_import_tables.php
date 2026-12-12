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
     * An import run is one CSV file on its way into the records. Its rows
     * are staged here as they were uploaded, checked without touching the
     * records, and imported on the queue. The run and its rows stay as the
     * history of what the file did.
     *
     * A gift says whether it was acknowledged before it was imported, so
     * that history brought in from elsewhere does not ask for receipts.
     */
    public function up(): void
    {
        Schema::create('import_runs', function (Blueprint $table) {
            $table->id()->generatedAs();
            $table->enum('type', ['constituents', 'gifts']);
            $table->enum('status', ['mapping', 'checking', 'ready', 'importing', 'finished', 'failed', 'canceled'])->default('mapping');
            $table->string('original_filename');
            $table->jsonb('headers');
            $table->jsonb('mapping')->default('{}');
            $table->jsonb('options')->default('{}');
            $table->enum('duplicate_policy', ['skip', 'update_blanks', 'create_new'])->default('skip');
            $table->integer('row_count')->default(0);
            $table->integer('new_count')->default(0);
            $table->integer('match_count')->default(0);
            $table->integer('issue_count')->default(0);
            $table->integer('processed_count')->default(0);
            $table->integer('created_count')->default(0);
            $table->integer('updated_count')->default(0);
            $table->integer('skipped_count')->default(0);
            $table->integer('failed_count')->default(0);
            $table->text('failure_reason')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('checked_at')->nullable();
            $table->timestampTz('started_at')->nullable();
            $table->timestampTz('finished_at')->nullable();
            $table->timestampsTz();

            $table->index('created_by');
        });

        Schema::create('import_run_rows', function (Blueprint $table) {
            $table->id()->generatedAs();
            $table->foreignId('import_run_id')->constrained()->cascadeOnDelete();
            $table->integer('row_number');
            $table->jsonb('cells');
            $table->jsonb('parsed')->nullable();
            $table->enum('status', ['pending', 'new', 'match', 'issue', 'created', 'updated', 'skipped', 'failed'])->default('pending');
            $table->text('message')->nullable();
            // A constituent that is merged away, or a draft that is discarded,
            // leaves the row without taking its history with it.
            $table->foreignId('constituent_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('gift_id')->nullable()->constrained()->nullOnDelete();

            $table->unique(['import_run_id', 'row_number']);
            $table->index(['import_run_id', 'status']);
            $table->index('constituent_id');
            $table->index('gift_id');
        });

        Schema::table('gifts', function (Blueprint $table) {
            $table->boolean('acknowledged_elsewhere')->default(false);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('gifts', function (Blueprint $table) {
            $table->dropColumn('acknowledged_elsewhere');
        });

        Schema::dropIfExists('import_run_rows');
        Schema::dropIfExists('import_runs');
    }
};
