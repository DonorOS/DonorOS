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
        Schema::create('interactions', function (Blueprint $table) {
            $table->id()->generatedAs();
            $table->enum('type', ['call', 'email', 'meeting', 'note', 'task']);
            $table->foreignId('constituent_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('household_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('gift_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('subject')->nullable();
            $table->text('body')->nullable();
            $table->timestampTz('occurred_at')->nullable();
            $table->date('due_on')->nullable();
            $table->foreignId('assigned_to')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('completed_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampsTz();

            $table->index(['constituent_id', 'occurred_at']);
            $table->index(['household_id', 'occurred_at']);
            $table->index('gift_id');
        });

        // Open tasks, by assignee and due date.
        DB::statement('CREATE INDEX interactions_open_tasks_index ON interactions (assigned_to, due_on) WHERE due_on IS NOT NULL AND completed_at IS NULL');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('interactions');
    }
};
