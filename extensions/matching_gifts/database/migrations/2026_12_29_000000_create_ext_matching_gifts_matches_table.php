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
     * One row for each match an employer is expected to make of a donor's
     * gift. The gift, the employer, and the gift the employer made in the
     * end are the core's, and are only pointed to.
     */
    public function up(): void
    {
        Schema::create('ext_matching_gifts_matches', function (Blueprint $table) {
            $table->id()->generatedAs();
            $table->foreignId('gift_id')->constrained('gifts')->cascadeOnDelete();
            // No foreign key: when two records of an employer are merged, the
            // core may delete the duplicate before `ConstituentMerged` is
            // raised, and a key that set this to null would lose the employer
            // the listener is about to follow. An id that is no longer on
            // file reads as no employer.
            $table->unsignedBigInteger('employer_id')->nullable();
            $table->bigInteger('amount_cents');
            $table->char('currency', 3);
            $table->string('status', 20);
            $table->date('submitted_on')->nullable();
            $table->date('received_on')->nullable();
            $table->foreignId('received_gift_id')->nullable()->constrained('gifts')->nullOnDelete();
            $table->string('closed_reason', 200)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->index(['status', 'id']);
            $table->index('employer_id');
            $table->index('received_gift_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('ext_matching_gifts_matches');
    }
};
