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
        Schema::create('tags', function (Blueprint $table) {
            $table->id()->generatedAs();
            $table->string('name', 100)->unique();
            $table->timestampsTz();
        });

        Schema::create('taggables', function (Blueprint $table) {
            $table->foreignId('tag_id')->constrained()->cascadeOnDelete();
            $table->string('taggable_type', 32);
            $table->unsignedBigInteger('taggable_id');
            $table->timestampTz('created_at')->nullable()->useCurrent();

            $table->primary(['tag_id', 'taggable_type', 'taggable_id']);
            $table->index(['taggable_type', 'taggable_id']);
        });

        Schema::create('custom_field_definitions', function (Blueprint $table) {
            $table->id()->generatedAs();
            $table->enum('entity', ['constituent', 'household', 'gift']);
            $table->string('key', 64);
            $table->string('label');
            $table->enum('type', ['text', 'number', 'boolean', 'date', 'select', 'multi_select']);
            $table->jsonb('options')->nullable();
            $table->boolean('is_required')->default(false);
            $table->integer('sort_order')->default(0);
            $table->timestampTz('archived_at')->nullable();
            $table->timestampsTz();

            $table->unique(['entity', 'key']);
        });

        Schema::create('external_references', function (Blueprint $table) {
            $table->id()->generatedAs();
            $table->string('referenceable_type', 32);
            $table->unsignedBigInteger('referenceable_id');
            $table->string('source', 64);
            $table->string('external_id');
            $table->timestampsTz();

            $table->unique(['source', 'referenceable_type', 'external_id']);
            $table->index(['referenceable_type', 'referenceable_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('external_references');
        Schema::dropIfExists('custom_field_definitions');
        Schema::dropIfExists('taggables');
        Schema::dropIfExists('tags');
    }
};
