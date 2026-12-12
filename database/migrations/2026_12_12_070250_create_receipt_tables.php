<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('number_sequences', function (Blueprint $table) {
            $table->string('name', 64)->primary();
            $table->bigInteger('next_value')->default(1);
        });

        Schema::create('receipts', function (Blueprint $table) {
            $table->id()->generatedAs();
            $table->bigInteger('receipt_number')->unique();
            $table->enum('type', ['single_gift', 'annual_statement']);
            $table->foreignId('constituent_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('household_id')->nullable()->constrained()->restrictOnDelete();
            $table->enum('delivery_method', ['email', 'pdf_print', 'letter']);
            $table->date('period_start')->nullable();
            $table->date('period_end')->nullable();
            $table->char('currency', 3)->default('USD');
            $table->bigInteger('total_amount_cents');
            $table->bigInteger('total_tax_deductible_cents');
            $table->string('recipient_name');
            $table->jsonb('snapshot');
            $table->text('body_html');
            $table->timestampTz('issued_at');
            $table->foreignId('issued_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('voided_at')->nullable();
            $table->string('void_reason')->nullable();
            $table->foreignId('replaces_receipt_id')->nullable()->unique()->constrained('receipts')->restrictOnDelete();
            $table->timestampsTz();

            $table->index('constituent_id');
            $table->index('household_id');
        });

        Schema::create('gift_receipt', function (Blueprint $table) {
            $table->foreignId('receipt_id')->constrained()->cascadeOnDelete();
            $table->foreignId('gift_id')->constrained()->restrictOnDelete();

            $table->primary(['receipt_id', 'gift_id']);
            $table->index('gift_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('gift_receipt');
        Schema::dropIfExists('receipts');
        Schema::dropIfExists('number_sequences');
    }
};
