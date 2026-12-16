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
     * Two constituents that a person has compared and found to be
     * different (RFC 001, section 1), so that the pair is not offered for
     * review again. The lower id is `constituent_id`: a pair is recorded
     * one way round.
     */
    public function up(): void
    {
        Schema::create('duplicate_dismissals', function (Blueprint $table) {
            $table->id()->generatedAs();
            $table->foreignId('constituent_id')->constrained()->cascadeOnDelete();
            $table->foreignId('other_constituent_id')->constrained('constituents')->cascadeOnDelete();
            $table->foreignId('dismissed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampsTz();

            $table->unique(['constituent_id', 'other_constituent_id']);
            $table->index('other_constituent_id');
            $table->index('dismissed_by');
        });

        if (Schema::getConnection()->getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared(<<<'SQL'
            ALTER TABLE duplicate_dismissals
                ADD CONSTRAINT duplicate_dismissals_ordered CHECK (constituent_id < other_constituent_id);
            SQL);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('duplicate_dismissals');
    }
};
