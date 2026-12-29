<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * When what a finished import read was cleared from its rows. Until
     * then a row holds its cells as they were read. The count of
     * constituents with more contact details than DonorOS keeps is read
     * from the rows, and is saved here before they are cleared.
     */
    public function up(): void
    {
        Schema::table('import_runs', function (Blueprint $table) {
            $table->timestamp('rows_cleared_at')->nullable();
            $table->unsignedInteger('more_contact_details_count')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('import_runs', function (Blueprint $table) {
            $table->dropColumn(['rows_cleared_at', 'more_contact_details_count']);
        });
    }
};
