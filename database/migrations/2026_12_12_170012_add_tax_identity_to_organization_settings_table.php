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
     * What a tax receipt states about the organization, and the fund a gift
     * goes to when none is named.
     */
    public function up(): void
    {
        Schema::table('organization_settings', function (Blueprint $table) {
            $table->string('legal_name')->nullable();
            $table->char('ein', 9)->nullable();
            $table->string('address_line1')->nullable();
            $table->string('address_line2')->nullable();
            $table->string('city', 120)->nullable();
            $table->string('region', 64)->nullable();
            $table->string('postal_code', 20)->nullable();
            $table->char('country', 2)->default('US');
            $table->string('contact_email')->nullable();
            $table->string('contact_phone', 32)->nullable();
            $table->text('receipt_disclosure')->nullable();
            $table->string('signer_name')->nullable();
            $table->string('signer_title')->nullable();
            $table->text('receipt_closing')->nullable();
            $table->foreignId('default_fund_id')->nullable()->constrained('funds')->restrictOnDelete();
        });

        if (Schema::getConnection()->getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared(<<<'SQL'
            ALTER TABLE organization_settings
                ADD CONSTRAINT organization_settings_ein_format CHECK (ein IS NULL OR ein ~ '^[0-9]{9}$'),
                ADD CONSTRAINT organization_settings_country_format CHECK (country = upper(country) AND length(country) = 2);
            SQL);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::getConnection()->getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                ALTER TABLE organization_settings
                    DROP CONSTRAINT IF EXISTS organization_settings_ein_format,
                    DROP CONSTRAINT IF EXISTS organization_settings_country_format;
                SQL);
        }

        Schema::table('organization_settings', function (Blueprint $table) {
            $table->dropConstrainedForeignId('default_fund_id');
            $table->dropColumn([
                'legal_name', 'ein', 'address_line1', 'address_line2', 'city', 'region', 'postal_code', 'country',
                'contact_email', 'contact_phone', 'receipt_disclosure', 'signer_name', 'signer_title', 'receipt_closing',
            ]);
        });
    }
};
