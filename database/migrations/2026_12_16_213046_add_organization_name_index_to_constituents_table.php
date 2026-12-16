<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * An import takes an organization for one on file when their names
     * agree, whatever their case. With this index that is a lookup, where
     * it was a reading of every constituent for each row.
     */
    public function up(): void
    {
        DB::statement('CREATE INDEX constituents_organization_name_lower_index ON constituents (lower(organization_name))');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::statement('DROP INDEX constituents_organization_name_lower_index');
    }
};
