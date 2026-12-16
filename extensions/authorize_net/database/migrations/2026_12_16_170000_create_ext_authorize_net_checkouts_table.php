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
     * A checkout is a gift a donor chose on a giving page and was sent to
     * Authorize.net to pay. Authorize.net carries no details with a payment,
     * so what the donor said waits here, encrypted with the application
     * key, until the payment is reported. No card detail is ever kept.
     */
    public function up(): void
    {
        Schema::create('ext_authorize_net_checkouts', function (Blueprint $table) {
            $table->id()->generatedAs();
            $table->string('reference', 20)->unique();
            $table->bigInteger('amount_cents');
            $table->char('currency', 3);
            $table->string('frequency', 16)->nullable();
            $table->foreignId('fund_id')->nullable()->constrained('funds')->nullOnDelete();
            $table->foreignId('campaign_id')->nullable()->constrained('campaigns')->nullOnDelete();
            $table->string('description');
            $table->string('cancel_url', 2048);
            $table->text('donor')->nullable();
            $table->text('form_token')->nullable();
            $table->timestampTz('token_expires_at')->nullable();
            $table->string('transaction_id', 32)->nullable();
            $table->string('customer_profile_id', 32)->nullable();
            $table->string('payment_profile_id', 32)->nullable();
            $table->string('subscription_id', 32)->nullable()->unique();
            $table->date('subscription_starts_on')->nullable();
            $table->timestampTz('completed_at')->nullable();
            $table->timestampsTz();

            $table->index(['completed_at', 'created_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('ext_authorize_net_checkouts');
    }
};
