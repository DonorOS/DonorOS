<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Every tool call, prompt, and resource read an AI connection makes, with
     * how it ended (RFC 003, section 3). Arguments that could hold a person's
     * details are redacted before they reach this table.
     */
    public function up(): void
    {
        Schema::create('mcp_audit_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->uuid('client_id')->nullable();
            $table->string('token_id', 100)->nullable()->index();
            $table->string('connection_name', 100);
            $table->enum('transport', ['http', 'stdio']);
            $table->enum('kind', ['tool', 'prompt', 'resource']);
            $table->string('name', 100);
            $table->enum('tier', ['read', 'draft']);
            $table->enum('outcome', ['succeeded', 'refused', 'denied', 'failed']);
            $table->json('arguments');
            $table->string('message', 255)->nullable();
            $table->nullableMorphs('subject');
            $table->unsignedInteger('duration_ms');
            $table->timestampTz('created_at');

            $table->index(['user_id', 'id']);
            $table->index(['client_id', 'id']);
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mcp_audit_logs');
    }
};
