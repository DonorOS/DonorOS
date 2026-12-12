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
     * No column here holds a card number, bank account number, routing number,
     * or security code, and none may be added. The processor's own identifiers
     * are the only payment references stored.
     */
    public function up(): void
    {
        Schema::create('gifts', function (Blueprint $table) {
            $table->id()->generatedAs();
            $table->enum('entry_type', ['gift', 'reversal'])->default('gift');
            $table->enum('status', ['draft', 'posted'])->default('draft');
            $table->foreignId('donor_id')->constrained('constituents')->restrictOnDelete();
            $table->date('gift_date');
            $table->bigInteger('amount_cents');
            $table->char('currency', 3)->default('USD');
            $table->bigInteger('fair_market_value_cents')->default(0);
            $table->bigInteger('tax_deductible_cents');
            $table->enum('payment_method', ['card', 'ach', 'check', 'cash', 'daf', 'stock', 'in_kind', 'other']);
            $table->string('check_number', 32)->nullable();
            $table->date('check_date')->nullable();
            $table->string('processor', 32)->nullable();
            $table->string('processor_payment_id')->nullable();
            $table->text('asset_description')->nullable();
            $table->text('memo')->nullable();
            $table->boolean('is_anonymous')->default(false);
            $table->foreignId('batch_id')->nullable()->constrained('gift_batches')->restrictOnDelete();
            $table->foreignId('pledge_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('recurring_plan_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('reverses_gift_id')->nullable()->constrained('gifts')->restrictOnDelete();
            $table->enum('reversal_reason', ['entry_error', 'refund', 'returned_payment', 'chargeback'])->nullable();
            $table->foreignId('replaces_gift_id')->nullable()->constrained('gifts')->restrictOnDelete();
            $table->jsonb('custom_fields')->default('{}');
            $table->foreignId('created_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('posted_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('posted_at')->nullable();
            $table->timestampsTz();

            $table->index(['donor_id', 'gift_date']);
            $table->index('gift_date');
            $table->index('posted_at');
            $table->index('batch_id');
            $table->index('pledge_id');
            $table->index('recurring_plan_id');
            $table->index('reverses_gift_id');
        });

        // An entry is replaced once.
        DB::statement('CREATE UNIQUE INDEX gifts_replaces_gift_id_unique ON gifts (replaces_gift_id) WHERE replaces_gift_id IS NOT NULL');

        // A processor event creates one entry, however many times its webhook is
        // delivered. A corrected re-entry repeats the original's identifier.
        DB::statement('CREATE UNIQUE INDEX gifts_processor_payment_unique ON gifts (processor, processor_payment_id) WHERE processor_payment_id IS NOT NULL AND replaces_gift_id IS NULL');

        Schema::create('gift_designations', function (Blueprint $table) {
            $table->id()->generatedAs();
            $table->foreignId('gift_id')->constrained()->cascadeOnDelete();
            $table->foreignId('fund_id')->constrained()->restrictOnDelete();
            $table->foreignId('campaign_id')->nullable()->constrained()->restrictOnDelete();
            $table->bigInteger('amount_cents');
            $table->timestampsTz();

            $table->index('gift_id');
            $table->index('fund_id');
            $table->index('campaign_id');
        });

        Schema::create('soft_credits', function (Blueprint $table) {
            $table->id()->generatedAs();
            $table->foreignId('gift_id')->constrained()->cascadeOnDelete();
            $table->foreignId('constituent_id')->constrained()->restrictOnDelete();
            $table->enum('type', ['daf_advisor', 'employer_match', 'household_member', 'peer_to_peer', 'tribute', 'solicitor', 'other']);
            $table->bigInteger('amount_cents');
            $table->foreignId('created_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampsTz();

            $table->unique(['gift_id', 'constituent_id']);
            $table->index('constituent_id');
        });

        Schema::create('gift_tributes', function (Blueprint $table) {
            $table->id()->generatedAs();
            $table->foreignId('gift_id')->unique()->constrained()->cascadeOnDelete();
            $table->enum('type', ['in_honor_of', 'in_memory_of']);
            $table->string('honoree_name');
            $table->foreignId('honoree_constituent_id')->nullable()->constrained('constituents')->nullOnDelete();
            $table->string('notifyee_name')->nullable();
            $table->string('notifyee_email')->nullable();
            $table->string('notifyee_line1')->nullable();
            $table->string('notifyee_line2')->nullable();
            $table->string('notifyee_city', 120)->nullable();
            $table->string('notifyee_region', 64)->nullable();
            $table->string('notifyee_postal_code', 20)->nullable();
            $table->char('notifyee_country', 2)->nullable();
            $table->timestampTz('notified_at')->nullable();
            $table->timestampsTz();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('gift_tributes');
        Schema::dropIfExists('soft_credits');
        Schema::dropIfExists('gift_designations');
        Schema::dropIfExists('gifts');
    }
};
