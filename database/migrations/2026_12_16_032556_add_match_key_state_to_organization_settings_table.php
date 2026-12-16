<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Where the one-time building of match keys stands for the
     * constituents an installation already had: the last constituent done,
     * and when the last of them was.
     */
    public function up(): void
    {
        Schema::table('organization_settings', function (Blueprint $table) {
            $table->timestampTz('match_keys_built_at')->nullable();
            $table->unsignedBigInteger('match_keys_cursor')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('organization_settings', function (Blueprint $table) {
            $table->dropColumn(['match_keys_built_at', 'match_keys_cursor']);
        });
    }
};
