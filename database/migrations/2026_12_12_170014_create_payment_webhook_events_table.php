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
     * One row for each event a payment gateway delivers. The unique index is
     * what makes a second delivery of the same event do nothing. The payload
     * is not kept: only its hash, so a retry reads the event from the gateway.
     */
    public function up(): void
    {
        Schema::create('payment_webhook_events', function (Blueprint $table) {
            $table->id()->generatedAs();
            $table->string('provider', 32);
            $table->string('external_event_id');
            $table->string('type', 120);
            $table->boolean('livemode')->default(false);
            $table->enum('status', ['received', 'processed', 'skipped', 'failed'])->default('received');
            $table->char('payload_hash', 64);
            $table->string('summary')->nullable();
            $table->text('error')->nullable();
            $table->integer('attempts')->default(0);
            $table->timestampTz('received_at');
            $table->timestampTz('processed_at')->nullable();
            $table->timestampsTz();

            $table->unique(['provider', 'external_event_id']);
            $table->index(['status', 'received_at']);
        });

        if (Schema::getConnection()->getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared(<<<'SQL'
            ALTER TABLE payment_webhook_events
                ADD CONSTRAINT payment_webhook_events_attempts_non_negative CHECK (attempts >= 0),
                ADD CONSTRAINT payment_webhook_events_processed_state CHECK (
                    (status IN ('processed', 'skipped')) = (processed_at IS NOT NULL)
                );
            SQL);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('payment_webhook_events');
    }
};
