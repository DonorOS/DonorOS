<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * When the organization finished first-run setup, and when the Getting
     * Started list on the Home page was put away. An installation that was
     * set up before the wizard existed has neither, and is shown no list.
     */
    public function up(): void
    {
        Schema::table('organization_settings', function (Blueprint $table) {
            $table->timestampTz('setup_completed_at')->nullable();
            $table->timestampTz('getting_started_dismissed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('organization_settings', function (Blueprint $table) {
            $table->dropColumn(['setup_completed_at', 'getting_started_dismissed_at']);
        });
    }
};
