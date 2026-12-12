<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * A batch carries what each new row starts from: the deposit date, the
     * payment method, and the fund and campaign most of its gifts go to.
     */
    public function up(): void
    {
        Schema::table('gift_batches', function (Blueprint $table) {
            $table->date('deposit_date')->nullable();
            $table->enum('default_payment_method', ['card', 'ach', 'check', 'cash', 'daf', 'stock', 'in_kind', 'other'])->default('check');
            $table->foreignId('default_fund_id')->nullable()->constrained('funds')->restrictOnDelete();
            $table->foreignId('default_campaign_id')->nullable()->constrained('campaigns')->restrictOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('gift_batches', function (Blueprint $table) {
            $table->dropConstrainedForeignId('default_campaign_id');
            $table->dropConstrainedForeignId('default_fund_id');
            $table->dropColumn(['deposit_date', 'default_payment_method']);
        });
    }
};
