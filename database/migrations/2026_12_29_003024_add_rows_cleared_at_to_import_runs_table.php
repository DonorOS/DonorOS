<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * When what a finished import read was cleared from its rows. Until
     * then a row holds its cells as they were read.
     */
    public function up(): void
    {
        Schema::table('import_runs', function (Blueprint $table) {
            $table->timestamp('rows_cleared_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('import_runs', function (Blueprint $table) {
            $table->dropColumn('rows_cleared_at');
        });
    }
};
