<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Whether the assistant is on, which is an admin's choice and starts
     * off, and the most an organization wants to spend on it in a month,
     * in cents of the US dollars AI providers bill in (RFC 004, section 6).
     */
    public function up(): void
    {
        Schema::table('organization_settings', function (Blueprint $table) {
            $table->boolean('assistant_enabled')->default(false);
            $table->unsignedBigInteger('assistant_monthly_limit_cents')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('organization_settings', function (Blueprint $table) {
            $table->dropColumn(['assistant_enabled', 'assistant_monthly_limit_cents']);
        });
    }
};
