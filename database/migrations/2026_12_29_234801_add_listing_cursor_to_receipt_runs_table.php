<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A run lists its recipients before it issues anything. A year's
     * statements for a large organization take longer to list than one job
     * may run, so the listing is done a slice at a time, and the run keeps
     * where it stands: the last donor or gift it has read. It is null
     * before the listing begins and again once it is complete, so a run
     * that was under way when this was added carries on issuing.
     */
    public function up(): void
    {
        Schema::table('receipt_runs', function (Blueprint $table) {
            $table->jsonb('listing_cursor')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('receipt_runs', function (Blueprint $table) {
            $table->dropColumn('listing_cursor');
        });
    }
};
