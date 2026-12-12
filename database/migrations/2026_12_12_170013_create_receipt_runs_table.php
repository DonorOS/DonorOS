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
     * A run issues many receipts at once and keeps count of what it did. A
     * receipt records the run it came from and where it was emailed.
     */
    public function up(): void
    {
        Schema::create('receipt_runs', function (Blueprint $table) {
            $table->id()->generatedAs();
            $table->enum('type', ['batch', 'unacknowledged', 'annual_statements']);
            $table->foreignId('gift_batch_id')->nullable()->constrained()->restrictOnDelete();
            $table->smallInteger('tax_year')->nullable();
            $table->enum('status', ['queued', 'running', 'finished', 'failed'])->default('queued');
            $table->integer('recipient_count')->default(0);
            $table->integer('issued_count')->default(0);
            $table->integer('emailed_count')->default(0);
            $table->integer('print_count')->default(0);
            $table->integer('held_count')->default(0);
            $table->integer('failed_count')->default(0);
            $table->jsonb('exceptions')->default('[]');
            $table->foreignId('created_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('started_at')->nullable();
            $table->timestampTz('finished_at')->nullable();
            $table->timestampsTz();
        });

        Schema::table('receipts', function (Blueprint $table) {
            $table->foreignId('receipt_run_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('emailed_to')->nullable();
            $table->timestampTz('emailed_at')->nullable();

            $table->index('receipt_run_id');
        });

        if (Schema::getConnection()->getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared(<<<'SQL'
            ALTER TABLE receipt_runs
                ADD CONSTRAINT receipt_runs_subject CHECK (
                    (type = 'batch') = (gift_batch_id IS NOT NULL)
                    AND (type = 'annual_statements') = (tax_year IS NOT NULL)
                ),
                ADD CONSTRAINT receipt_runs_counts_non_negative CHECK (
                    recipient_count >= 0 AND issued_count >= 0 AND emailed_count >= 0
                    AND print_count >= 0 AND held_count >= 0 AND failed_count >= 0
                );

            ALTER TABLE receipts
                ADD CONSTRAINT receipts_emailed_pair CHECK ((emailed_to IS NULL) = (emailed_at IS NULL));
            SQL);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::getConnection()->getDriverName() === 'pgsql') {
            DB::unprepared('ALTER TABLE receipts DROP CONSTRAINT IF EXISTS receipts_emailed_pair');
        }

        Schema::table('receipts', function (Blueprint $table) {
            $table->dropIndex(['receipt_run_id']);
        });

        Schema::table('receipts', function (Blueprint $table) {
            $table->dropConstrainedForeignId('receipt_run_id');
            $table->dropColumn(['emailed_to', 'emailed_at']);
        });

        Schema::dropIfExists('receipt_runs');
    }
};
