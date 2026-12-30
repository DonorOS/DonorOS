<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A receipt was recorded as emailed when its message was put on the
     * queue, before any mail provider had seen it, and stayed so when the
     * provider refused it. A receipt now keeps what became of the email
     * that was last asked for: `email_queued_at` while the message waits to
     * be sent, and `email_failed_at` once it could not be. `emailed_to` and
     * `emailed_at` are set when the provider accepts the message.
     *
     * A receipt emailed before this was added keeps `emailed_at` as it was
     * recorded then.
     */
    public function up(): void
    {
        Schema::table('receipts', function (Blueprint $table) {
            $table->timestampTz('email_queued_at')->nullable();
            $table->timestampTz('email_failed_at')->nullable();
        });

        // Few receipts wait or have failed at a time, and a page asks for
        // only those, so each index holds only them.
        DB::statement('CREATE INDEX receipts_email_queued_index ON receipts (email_queued_at) WHERE email_queued_at IS NOT NULL');
        DB::statement('CREATE INDEX receipts_email_failed_index ON receipts (email_failed_at) WHERE email_failed_at IS NOT NULL');

        if (Schema::getConnection()->getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared(<<<'SQL'
            ALTER TABLE receipts
                ADD CONSTRAINT receipts_email_outcome CHECK (email_queued_at IS NULL OR email_failed_at IS NULL);
            SQL);
    }

    public function down(): void
    {
        if (Schema::getConnection()->getDriverName() === 'pgsql') {
            DB::unprepared('ALTER TABLE receipts DROP CONSTRAINT IF EXISTS receipts_email_outcome');
        }

        DB::statement('DROP INDEX IF EXISTS receipts_email_queued_index');
        DB::statement('DROP INDEX IF EXISTS receipts_email_failed_index');

        Schema::table('receipts', function (Blueprint $table) {
            $table->dropColumn(['email_queued_at', 'email_failed_at']);
        });
    }
};
