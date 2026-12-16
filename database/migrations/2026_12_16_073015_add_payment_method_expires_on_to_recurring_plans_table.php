<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The month the card on file expires, kept as that month's last day. It
     * is what the gateway last reported, and is not a card number.
     */
    public function up(): void
    {
        Schema::table('recurring_plans', function (Blueprint $table) {
            $table->date('payment_method_expires_on')->nullable();

            $table->index(['status', 'payment_method_expires_on']);
        });

        if (Schema::getConnection()->getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared(<<<'SQL'
            ALTER TABLE recurring_plans
                ADD CONSTRAINT recurring_plans_expiry_only_for_card
                CHECK (payment_method_expires_on IS NULL OR payment_method = 'card');
            SQL);
    }

    public function down(): void
    {
        if (Schema::getConnection()->getDriverName() === 'pgsql') {
            DB::unprepared('ALTER TABLE recurring_plans DROP CONSTRAINT recurring_plans_expiry_only_for_card;');
        }

        Schema::table('recurring_plans', function (Blueprint $table) {
            $table->dropIndex(['status', 'payment_method_expires_on']);
            $table->dropColumn('payment_method_expires_on');
        });
    }
};
