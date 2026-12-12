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
     * The sentence in which a receipt states the organization's tax status.
     * It starts as the standard wording for a 501(c)(3) public charity, so
     * receipts read as they did, and is the organization's to change.
     */
    public function up(): void
    {
        Schema::table('organization_settings', function (Blueprint $table) {
            $table->text('receipt_tax_status')
                ->default('{legal_name} is exempt from federal income tax under Section 501(c)(3) of the Internal Revenue Code. EIN {ein}.');
        });

        if (Schema::getConnection()->getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared(<<<'SQL'
            ALTER TABLE organization_settings
                ADD CONSTRAINT organization_settings_receipt_tax_status_not_blank CHECK (btrim(receipt_tax_status) <> '');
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
                    DROP CONSTRAINT IF EXISTS organization_settings_receipt_tax_status_not_blank;
                SQL);
        }

        Schema::table('organization_settings', function (Blueprint $table) {
            $table->dropColumn('receipt_tax_status');
        });
    }
};
