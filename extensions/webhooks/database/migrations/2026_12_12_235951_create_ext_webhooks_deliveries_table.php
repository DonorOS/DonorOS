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
     * One row for each event sent to an endpoint, with what became of it.
     * The payload holds the event's ids and values. A response body is
     * never kept.
     */
    public function up(): void
    {
        Schema::create('ext_webhooks_deliveries', function (Blueprint $table) {
            $table->id()->generatedAs();
            $table->uuid('uuid')->unique();
            $table->foreignId('endpoint_id')->constrained('ext_webhooks_endpoints')->cascadeOnDelete();
            $table->string('event', 64);
            $table->jsonb('payload');
            $table->boolean('is_test')->default(false);
            $table->enum('status', ['pending', 'delivered', 'failed'])->default('pending');
            $table->smallInteger('attempts')->default(0);
            $table->smallInteger('response_status')->nullable();
            $table->integer('duration_ms')->nullable();
            $table->string('error')->nullable();
            $table->timestampTz('last_attempt_at')->nullable();
            $table->timestampTz('next_attempt_at')->nullable();
            $table->timestampTz('delivered_at')->nullable();
            $table->timestampsTz();

            $table->index(['endpoint_id', 'id']);
            $table->index('created_at');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('ext_webhooks_deliveries');
    }
};
