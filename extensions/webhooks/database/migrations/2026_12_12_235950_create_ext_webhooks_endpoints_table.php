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
     * An endpoint is an address that receives the events it subscribed to.
     * Its signing secret is stored encrypted with the application key.
     */
    public function up(): void
    {
        Schema::create('ext_webhooks_endpoints', function (Blueprint $table) {
            $table->id()->generatedAs();
            $table->string('name', 100);
            $table->string('url', 2048);
            $table->text('secret');
            $table->jsonb('events');
            $table->boolean('includes_contact')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestampsTz();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('ext_webhooks_endpoints');
    }
};
