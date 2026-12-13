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
     * A run's recipients are listed when it begins, one row to a receipt it
     * sets out to issue. The run works through them a few at a time, and
     * each row keeps what became of its recipient.
     */
    public function up(): void
    {
        Schema::create('receipt_run_recipients', function (Blueprint $table) {
            $table->id()->generatedAs();
            $table->foreignId('receipt_run_id')->constrained()->cascadeOnDelete();
            $table->integer('position');
            $table->string('name');
            // A constituent that is merged away, or a household that is
            // emptied, leaves the row without taking its history with it.
            $table->foreignId('gift_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('constituent_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('household_id')->nullable()->constrained()->nullOnDelete();
            $table->enum('channel', ['email', 'print', 'missing_address', 'not_permitted']);
            $table->enum('status', ['pending', 'issued', 'held', 'failed', 'skipped'])->default('pending');
            $table->text('reason')->nullable();
            $table->foreignId('receipt_id')->nullable()->constrained()->nullOnDelete();

            $table->unique(['receipt_run_id', 'position']);
            $table->index(['receipt_run_id', 'status']);
            $table->index('gift_id');
            $table->index('constituent_id');
            $table->index('household_id');
            $table->index('receipt_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('receipt_run_recipients');
    }
};
