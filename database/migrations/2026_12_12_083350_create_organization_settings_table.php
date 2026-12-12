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
     * One row holds the profile of the organization that owns the database.
     * The annual goal is in cents of the base currency.
     */
    public function up(): void
    {
        Schema::create('organization_settings', function (Blueprint $table) {
            $table->id()->generatedAs();
            $table->string('name');
            $table->unsignedTinyInteger('fiscal_year_start_month')->default(1);
            $table->char('currency', 3)->default('USD');
            $table->bigInteger('annual_goal_cents')->nullable();
            $table->timestampsTz();
        });

        if (Schema::getConnection()->getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared(<<<'SQL'
            ALTER TABLE organization_settings
                ADD CONSTRAINT organization_settings_single_row CHECK (id = 1),
                ADD CONSTRAINT organization_settings_fiscal_month CHECK (fiscal_year_start_month BETWEEN 1 AND 12),
                ADD CONSTRAINT organization_settings_currency_format CHECK (currency = upper(currency) AND length(currency) = 3),
                ADD CONSTRAINT organization_settings_goal_positive CHECK (annual_goal_cents IS NULL OR annual_goal_cents > 0);
            SQL);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('organization_settings');
    }
};
