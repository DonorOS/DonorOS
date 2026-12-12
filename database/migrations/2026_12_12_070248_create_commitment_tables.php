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
     */
    public function up(): void
    {
        Schema::create('gift_batches', function (Blueprint $table) {
            $table->id()->generatedAs();
            $table->string('name')->nullable();
            $table->char('currency', 3)->default('USD');
            $table->integer('expected_count')->nullable();
            $table->bigInteger('expected_total_cents')->nullable();
            $table->enum('status', ['open', 'closed', 'posted'])->default('open');
            $table->timestampTz('closed_at')->nullable();
            $table->foreignId('closed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('posted_at')->nullable();
            $table->foreignId('posted_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampsTz();
        });

        Schema::create('pledges', function (Blueprint $table) {
            $table->id()->generatedAs();
            $table->foreignId('constituent_id')->constrained()->restrictOnDelete();
            $table->foreignId('fund_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('campaign_id')->nullable()->constrained()->restrictOnDelete();
            $table->bigInteger('total_cents');
            $table->char('currency', 3)->default('USD');
            $table->enum('frequency', ['one_time', 'monthly', 'quarterly', 'annual', 'irregular']);
            $table->bigInteger('installment_cents')->nullable();
            $table->date('pledged_on');
            $table->date('starts_on');
            $table->date('ends_on')->nullable();
            $table->enum('status', ['active', 'fulfilled', 'written_off', 'canceled'])->default('active');
            $table->foreignId('created_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampsTz();

            $table->index('constituent_id');
            $table->index('status');
        });

        Schema::create('recurring_plans', function (Blueprint $table) {
            $table->id()->generatedAs();
            $table->foreignId('constituent_id')->constrained()->restrictOnDelete();
            $table->foreignId('fund_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('campaign_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('pledge_id')->nullable()->constrained()->restrictOnDelete();
            $table->bigInteger('amount_cents');
            $table->char('currency', 3)->default('USD');
            $table->enum('frequency', ['weekly', 'monthly', 'quarterly', 'annual']);
            $table->enum('status', ['active', 'past_due', 'paused', 'canceled', 'failed'])->default('active');
            $table->enum('payment_method', ['card', 'ach', 'check', 'cash', 'daf', 'stock', 'in_kind', 'other']);
            $table->string('processor', 32)->nullable();
            $table->string('processor_subscription_id')->nullable();
            $table->date('started_on');
            $table->date('next_charge_on')->nullable();
            $table->integer('failure_count')->default(0);
            $table->timestampTz('last_failed_at')->nullable();
            $table->string('last_failure_reason')->nullable();
            $table->timestampTz('canceled_at')->nullable();
            $table->timestampsTz();

            $table->index('constituent_id');
            $table->index(['status', 'next_charge_on']);
        });

        // A processor subscription belongs to one plan.
        DB::statement('CREATE UNIQUE INDEX recurring_plans_processor_subscription_unique ON recurring_plans (processor, processor_subscription_id) WHERE processor_subscription_id IS NOT NULL');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('recurring_plans');
        Schema::dropIfExists('pledges');
        Schema::dropIfExists('gift_batches');
    }
};
