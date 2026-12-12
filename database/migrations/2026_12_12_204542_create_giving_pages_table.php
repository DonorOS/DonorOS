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
     * A giving page is a public form where a donor chooses a gift and is
     * sent to the gateway to pay. A fund says whether donors may choose it
     * there. A gift and a recurring plan keep the page they came from.
     */
    public function up(): void
    {
        Schema::create('giving_pages', function (Blueprint $table) {
            $table->id()->generatedAs();
            $table->string('title');
            $table->string('slug', 80)->unique();
            $table->text('intro')->nullable();
            $table->foreignId('fund_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('campaign_id')->nullable()->constrained()->restrictOnDelete();
            $table->jsonb('preset_amounts')->default('[]');
            $table->boolean('allow_recurring')->default(true);
            $table->boolean('allow_fee_coverage')->default(true);
            $table->boolean('is_published')->default(false);
            $table->boolean('is_default')->default(false);
            $table->timestampTz('archived_at')->nullable();
            $table->timestampsTz();

            $table->index('fund_id');
            $table->index('campaign_id');
        });

        // One page at most answers at /give.
        DB::statement('CREATE UNIQUE INDEX giving_pages_one_default ON giving_pages (is_default) WHERE is_default');

        Schema::table('funds', function (Blueprint $table) {
            $table->boolean('is_public')->default(false);
        });

        foreach (['gifts', 'recurring_plans'] as $name) {
            $this->addGivingPageTo($name);
        }

        if (Schema::getConnection()->getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared(<<<'SQL'
            ALTER TABLE giving_pages
                ADD CONSTRAINT giving_pages_slug_format CHECK (slug ~ '^[a-z0-9]+(-[a-z0-9]+)*$'),
                ADD CONSTRAINT giving_pages_default_is_public CHECK (NOT is_default OR (is_published AND archived_at IS NULL));
            SQL);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        foreach (['recurring_plans', 'gifts'] as $name) {
            $this->keepingPartialIndexes($name, fn () => Schema::table($name, function (Blueprint $table) {
                $table->dropIndex(['giving_page_id']);
                $table->dropConstrainedForeignId('giving_page_id');
            }));
        }

        Schema::table('funds', function (Blueprint $table) {
            $table->dropColumn('is_public');
        });

        Schema::dropIfExists('giving_pages');
    }

    /**
     * Add the column that names a giving page. SQLite adds a foreign key to
     * an existing table by building the table again, which leaves out the
     * checks on its columns and the conditions of its partial indexes. There
     * the column is added in place, which SQLite allows for a column that
     * may be null.
     */
    private function addGivingPageTo(string $name): void
    {
        if (Schema::getConnection()->getDriverName() === 'sqlite') {
            DB::statement("ALTER TABLE {$name} ADD COLUMN giving_page_id integer REFERENCES giving_pages (id) ON DELETE RESTRICT");
        } else {
            Schema::table($name, function (Blueprint $table) {
                $table->foreignId('giving_page_id')->nullable()->constrained()->restrictOnDelete();
            });
        }

        Schema::table($name, function (Blueprint $table) {
            $table->index('giving_page_id');
        });
    }

    /**
     * Change a table that has partial indexes in a way that SQLite can only
     * make by building the table again. The copy it makes of each index
     * leaves out the condition, so the partial indexes are set aside for
     * the change and created again as they were declared.
     */
    private function keepingPartialIndexes(string $table, Closure $change): void
    {
        $indexes = Schema::getConnection()->getDriverName() === 'sqlite'
            ? DB::select("select name, sql from sqlite_master where type = 'index' and tbl_name = ? and sql like '% where %'", [$table])
            : [];

        foreach ($indexes as $index) {
            DB::statement("DROP INDEX \"{$index->name}\"");
        }

        $change();

        foreach ($indexes as $index) {
            DB::statement($index->sql);
        }
    }
};
