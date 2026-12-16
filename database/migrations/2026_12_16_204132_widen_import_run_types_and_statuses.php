<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const array TYPES = ['funds', 'campaigns', 'constituents', 'gifts', 'notes'];

    private const array STATUSES = ['staging', 'mapping', 'checking', 'ready', 'importing', 'finished', 'failed', 'canceled'];

    private const array POLICIES = ['skip', 'update_blanks', 'create_new'];

    /**
     * Run the migrations.
     *
     * An import brings in funds, campaigns, and notes as well as
     * constituents and gifts, and a run whose rows are still being read
     * from another system is staging. These are the kinds and the statuses
     * that section 9 of RFC 001 lists. A row of a fund or campaign import
     * names the fund or campaign it matched or created.
     */
    public function up(): void
    {
        $this->allow(self::TYPES, self::STATUSES);

        foreach (['fund_id' => 'funds', 'campaign_id' => 'campaigns'] as $column => $table) {
            $this->addLink($column, $table);
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('import_run_rows', function (Blueprint $table) {
            $table->dropIndex(['fund_id']);
            $table->dropIndex(['campaign_id']);
        });

        if (Schema::getConnection()->getDriverName() === 'sqlite') {
            Schema::table('import_run_rows', function (Blueprint $table) {
                $table->dropColumn(['fund_id', 'campaign_id']);
            });
        } else {
            Schema::table('import_run_rows', function (Blueprint $table) {
                $table->dropConstrainedForeignId('fund_id');
                $table->dropConstrainedForeignId('campaign_id');
            });
        }

        $this->allow(['constituents', 'gifts'], array_values(array_diff(self::STATUSES, ['staging'])));
    }

    /**
     * Say which kinds of import and which statuses a run may have.
     *
     * The three columns are text with a check that has no name of its own.
     * PostgreSQL is asked which checks they are, and each is replaced by
     * one that is named. SQLite changes a check only by building the table
     * again, and the copy keeps the check of no column it is not told
     * about, so all three are stated.
     *
     * @param  list<string>  $types
     * @param  list<string>  $statuses
     */
    private function allow(array $types, array $statuses): void
    {
        if (Schema::getConnection()->getDriverName() !== 'pgsql') {
            Schema::table('import_runs', function (Blueprint $table) use ($types, $statuses) {
                $table->enum('type', $types)->change();
                $table->enum('status', $statuses)->default('mapping')->change();
                $table->enum('duplicate_policy', self::POLICIES)->default('skip')->change();
            });

            return;
        }

        foreach (['type' => $types, 'status' => $statuses] as $column => $values) {
            $checks = DB::select(<<<'SQL'
                select c.conname
                from pg_constraint c
                join pg_attribute a on a.attrelid = c.conrelid and a.attnum = any (c.conkey)
                where c.conrelid = 'import_runs'::regclass and c.contype = 'c' and cardinality(c.conkey) = 1 and a.attname = ?
                SQL, [$column]);

            foreach ($checks as $check) {
                DB::statement("ALTER TABLE import_runs DROP CONSTRAINT \"{$check->conname}\"");
            }

            $list = implode(', ', array_map(fn (string $value): string => "'{$value}'", $values));

            DB::statement("ALTER TABLE import_runs ADD CONSTRAINT import_runs_{$column}_known CHECK ({$column} IN ({$list}))");
        }
    }

    /**
     * Add the column that names a record a row matched or created. SQLite
     * adds a foreign key to an existing table by building the table again,
     * which leaves out the check on the row's status. There the column is
     * added in place, which SQLite allows for a column that may be null.
     */
    private function addLink(string $column, string $references): void
    {
        if (Schema::getConnection()->getDriverName() === 'sqlite') {
            DB::statement("ALTER TABLE import_run_rows ADD COLUMN {$column} integer REFERENCES {$references} (id) ON DELETE SET NULL");
        } else {
            Schema::table('import_run_rows', function (Blueprint $table) use ($column, $references) {
                $table->foreignId($column)->nullable()->constrained($references)->nullOnDelete();
            });
        }

        Schema::table('import_run_rows', function (Blueprint $table) use ($column) {
            $table->index($column);
        });
    }
};
