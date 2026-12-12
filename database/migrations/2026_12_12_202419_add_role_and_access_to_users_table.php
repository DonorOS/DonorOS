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
     * A user has one role, which decides what they may see and change. The
     * column defaults to the role that can change nothing. Everyone who had
     * an account before roles existed could do everything, so they become
     * admins.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('role', 32)->default('viewer');
            $table->timestampTz('invited_at')->nullable();
            $table->timestampTz('deactivated_at')->nullable();
            $table->timestampTz('last_login_at')->nullable();
        });

        DB::table('users')->update(['role' => 'admin']);

        if (Schema::getConnection()->getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared(<<<'SQL'
            ALTER TABLE users
                ADD CONSTRAINT users_role_known CHECK (role IN ('admin', 'development', 'finance', 'viewer'));
            SQL);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::getConnection()->getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                ALTER TABLE users
                    DROP CONSTRAINT IF EXISTS users_role_known;
                SQL);
        }

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['role', 'invited_at', 'deactivated_at', 'last_login_at']);
        });
    }
};
