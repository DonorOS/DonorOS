<?php

declare(strict_types=1);

use App\Services\Reporting\ReportingViews;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations. The reporting views are for tools that read
     * PostgreSQL. SQLite, for development and tests, has none.
     */
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        app(ReportingViews::class)->create();
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        app(ReportingViews::class)->drop();
    }
};
