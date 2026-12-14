<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The two switches an admin holds over AI connections (RFC 003): whether
     * they may connect at all, and whether they may only read. Connections
     * are allowed, to draft as well as read, until an admin says otherwise.
     */
    public function up(): void
    {
        Schema::table('organization_settings', function (Blueprint $table) {
            $table->boolean('mcp_enabled')->default(true);
            $table->boolean('mcp_read_only')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('organization_settings', function (Blueprint $table) {
            $table->dropColumn(['mcp_enabled', 'mcp_read_only']);
        });
    }
};
