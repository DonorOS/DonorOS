<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The assistant inside the workspace (RFC 004, sections 5 and 6).
     *
     * A conversation belongs to one person in one signed-in browser and is
     * kept for a day. What was said is encrypted with APP_KEY. What each
     * request to the AI provider used is kept apart from it, with nothing
     * of what was asked, so that the month's use can still be counted.
     */
    public function up(): void
    {
        Schema::create('assistant_conversations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            // A hash of the session the conversation is held in.
            $table->string('session_key', 64);
            $table->enum('status', ['ready', 'working', 'awaiting_approval', 'stalled'])->default('ready');
            $table->unsignedInteger('turn')->default(0);
            // Requests made to the provider for the current question.
            $table->unsignedInteger('steps')->default(0);
            // The areas of DonorOS whose tools the current question may use.
            $table->json('areas');
            $table->json('screen');
            // Why the last step could not be finished, in words fit to show.
            $table->string('problem', 255)->nullable();
            // Held by the request that is asking the provider now.
            $table->string('claim', 40)->nullable();
            $table->timestampTz('claimed_until')->nullable()->index();
            $table->timestampTz('last_used_at')->index();
            $table->timestampsTz();

            $table->unique(['user_id', 'session_key']);
        });

        Schema::create('assistant_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conversation_id')->constrained('assistant_conversations')->cascadeOnDelete();
            $table->unsignedInteger('turn');
            $table->enum('kind', ['question', 'reply', 'lookup', 'draft']);
            // Set on a draft: what the person decided about it.
            $table->enum('decision', ['pending', 'saved', 'declined', 'refused'])->nullable();
            $table->text('content');
            $table->timestampsTz();

            $table->index(['conversation_id', 'id']);
        });

        Schema::create('assistant_usage', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->string('provider', 32);
            $table->string('model', 100);
            $table->string('area', 32);
            $table->unsignedInteger('input_tokens');
            $table->unsignedInteger('output_tokens');
            $table->unsignedInteger('cache_read_tokens');
            $table->unsignedInteger('cache_write_tokens');
            // An estimate in millionths of a US dollar. Null where no price is known.
            $table->unsignedBigInteger('cost_micros')->nullable();
            $table->timestampTz('created_at')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('assistant_usage');
        Schema::dropIfExists('assistant_messages');
        Schema::dropIfExists('assistant_conversations');
    }
};
