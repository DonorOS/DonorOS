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
     * A table of the extension's own, named `ext_<slug>_*`. It never adds a
     * column, an index, or a constraint to a core table.
     */
    public function up(): void
    {
        Schema::create('ext_volunteer_hours_shifts', function (Blueprint $table) {
            $table->id()->generatedAs();
            // Whose shift it was, with no foreign key. When two records of a
            // person are merged, the core may delete the duplicate before it
            // raises `ConstituentMerged`, and a key would take the shifts
            // with it before the listener could move them.
            $table->unsignedBigInteger('constituent_id');
            $table->date('worked_on');
            // Whole minutes. A fraction of an hour kept as a float would not
            // add up, for the reason money is kept in cents.
            $table->unsignedInteger('minutes');
            $table->string('activity', 120);
            // A foreign key to a core table lets the core remove its row:
            // it sets null, or it cascades. It never stands in the way.
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            // One index for each way the rows are read: a person's, and everyone's by date.
            $table->index(['constituent_id', 'worked_on']);
            $table->index('worked_on');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('ext_volunteer_hours_shifts');
    }
};
