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
     * A run says how its rows arrived, and whose identifiers they carry.
     * The identifiers of an uploaded file are kept under `legacy_import`,
     * as they were before, and those of another system under a name of its
     * own, so that the same number from two systems names two records.
     */
    public function up(): void
    {
        Schema::table('import_runs', function (Blueprint $table) {
            $table->string('source', 32)->default('csv');
            $table->string('reference_source', 64)->default('legacy_import');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('import_runs', function (Blueprint $table) {
            $table->dropColumn(['source', 'reference_source']);
        });
    }
};
