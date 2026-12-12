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
        Schema::create('funds', function (Blueprint $table) {
            $table->id()->generatedAs();
            $table->string('name')->unique();
            $table->string('code', 32)->nullable()->unique();
            $table->string('gl_code', 64)->nullable();
            $table->enum('restriction', ['unrestricted', 'restricted'])->default('unrestricted');
            $table->text('description')->nullable();
            $table->timestampTz('archived_at')->nullable();
            $table->timestampsTz();
        });

        Schema::create('campaigns', function (Blueprint $table) {
            $table->id()->generatedAs();
            $table->foreignId('parent_id')->nullable()->constrained('campaigns')->restrictOnDelete();
            $table->string('name');
            $table->string('code', 32)->nullable()->unique();
            $table->date('starts_on')->nullable();
            $table->date('ends_on')->nullable();
            $table->bigInteger('goal_cents')->nullable();
            $table->char('currency', 3)->default('USD');
            $table->text('description')->nullable();
            $table->timestampTz('archived_at')->nullable();
            $table->timestampsTz();

            $table->index('parent_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('campaigns');
        Schema::dropIfExists('funds');
    }
};
