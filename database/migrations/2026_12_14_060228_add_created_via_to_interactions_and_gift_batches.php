<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The AI connection that logged a note or opened a batch, such as
     * "Claude", shown beside its author (RFC 003). Null for everything a
     * person entered in the workspace.
     */
    public function up(): void
    {
        Schema::table('interactions', function (Blueprint $table) {
            $table->string('created_via', 64)->nullable();
        });

        Schema::table('gift_batches', function (Blueprint $table) {
            $table->string('created_via', 64)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('interactions', function (Blueprint $table) {
            $table->dropColumn('created_via');
        });

        Schema::table('gift_batches', function (Blueprint $table) {
            $table->dropColumn('created_via');
        });
    }
};
