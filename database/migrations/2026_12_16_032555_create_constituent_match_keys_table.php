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
     * What a constituent's name and contact details come to once spelling,
     * spacing, and punctuation are set aside (RFC 001, section 1). Two
     * records for one person share a key, and are found through the index
     * on it. The table is derived: `MatchKeyService` writes it, and every
     * row can be worked out again.
     */
    public function up(): void
    {
        Schema::create('constituent_match_keys', function (Blueprint $table) {
            $table->id()->generatedAs();
            $table->foreignId('constituent_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 24);
            $table->string('key', 191);

            $table->unique(['constituent_id', 'kind', 'key']);
            $table->index(['kind', 'key']);
        });

        if (Schema::getConnection()->getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared(<<<'SQL'
            ALTER TABLE constituent_match_keys
                ADD CONSTRAINT constituent_match_keys_kind_known CHECK (kind IN ('email', 'phone', 'email_name', 'phone_name', 'name_postal', 'name_street', 'phonetic'));
            SQL);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('constituent_match_keys');
    }
};
