<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const array ROLES = ['board_member', 'employee', 'daf_advisor', 'owner', 'contact', 'other'];

    private const array CONNECTION_TYPES = ['parent_child', 'sibling', 'family', 'friend', 'introduction'];

    /**
     * Run the migrations.
     *
     * An affiliation is unique only while it is current, so that someone
     * can return to a role they once held, and an organization has one
     * primary contact. A connection links one person to another. Section 1
     * of RFC 001 describes both.
     */
    public function up(): void
    {
        $this->settlePrimaryContacts();

        Schema::table('affiliations', function (Blueprint $table) {
            $table->dropUnique(['constituent_id', 'organization_id', 'role']);
        });

        $this->allowRoles(self::ROLES);

        Schema::table('affiliations', function (Blueprint $table) {
            $table->index('constituent_id');
        });

        DB::statement('CREATE UNIQUE INDEX affiliations_current_role_unique ON affiliations (constituent_id, organization_id, role) WHERE ended_on IS NULL');
        DB::statement('CREATE UNIQUE INDEX affiliations_primary_contact_unique ON affiliations (organization_id) WHERE is_primary_contact');

        Schema::create('constituent_connections', function (Blueprint $table) {
            $table->id()->generatedAs();
            $table->foreignId('from_constituent_id')->constrained('constituents')->cascadeOnDelete();
            $table->foreignId('to_constituent_id')->constrained('constituents')->cascadeOnDelete();
            $table->enum('type', self::CONNECTION_TYPES);
            $table->string('description')->nullable();
            $table->timestampsTz();

            $table->index('from_constituent_id');
            $table->index('to_constituent_id');
        });

        [$lower, $higher] = $this->isPostgres() ? ['least', 'greatest'] : ['min', 'max'];
        $pair = '(from_constituent_id, to_constituent_id)';

        DB::statement("CREATE UNIQUE INDEX constituent_connections_pair_unique ON constituent_connections ({$lower}{$pair}, {$higher}{$pair}, type)");

        if ($this->isPostgres()) {
            DB::statement('ALTER TABLE affiliations ADD CONSTRAINT affiliations_primary_contact_current CHECK (NOT is_primary_contact OR ended_on IS NULL)');
            DB::statement('ALTER TABLE constituent_connections ADD CONSTRAINT constituent_connections_distinct_people CHECK (from_constituent_id <> to_constituent_id)');
        }
    }

    /**
     * Reverse the migrations.
     *
     * The earlier table held one affiliation of a role, whenever it was. Of
     * several, the current one is kept, or the latest that was entered.
     */
    public function down(): void
    {
        Schema::dropIfExists('constituent_connections');

        if ($this->isPostgres()) {
            DB::statement('ALTER TABLE affiliations DROP CONSTRAINT affiliations_primary_contact_current');
        }

        DB::statement('DROP INDEX affiliations_current_role_unique');
        DB::statement('DROP INDEX affiliations_primary_contact_unique');

        DB::table('affiliations')->where('role', 'contact')->update(['role' => 'other']);
        DB::statement(<<<'SQL'
            DELETE FROM affiliations
            WHERE EXISTS (
                SELECT 1 FROM affiliations kept
                WHERE kept.constituent_id = affiliations.constituent_id
                  AND kept.organization_id = affiliations.organization_id
                  AND kept.role = affiliations.role
                  AND (
                      (kept.ended_on IS NULL AND affiliations.ended_on IS NOT NULL)
                      OR ((kept.ended_on IS NULL) = (affiliations.ended_on IS NULL) AND kept.id > affiliations.id)
                  )
            )
            SQL);

        Schema::table('affiliations', function (Blueprint $table) {
            $table->dropIndex(['constituent_id']);
        });

        $this->allowRoles(array_values(array_diff(self::ROLES, ['contact'])));

        Schema::table('affiliations', function (Blueprint $table) {
            $table->unique(['constituent_id', 'organization_id', 'role']);
        });
    }

    /**
     * Leave each organization the first of its current primary contacts.
     * Nothing kept an organization to one before.
     */
    private function settlePrimaryContacts(): void
    {
        DB::table('affiliations')->whereNotNull('ended_on')->where('is_primary_contact', true)->update(['is_primary_contact' => false]);

        DB::statement(<<<'SQL'
            UPDATE affiliations SET is_primary_contact = false
            WHERE is_primary_contact AND EXISTS (
                SELECT 1 FROM affiliations earlier
                WHERE earlier.organization_id = affiliations.organization_id
                  AND earlier.is_primary_contact
                  AND earlier.id < affiliations.id
            )
            SQL);
    }

    /**
     * Say which roles an affiliation may have. On PostgreSQL the column is
     * text with a check, which is replaced by one that is named. SQLite
     * changes a check by building the table again.
     *
     * @param  list<string>  $roles
     */
    private function allowRoles(array $roles): void
    {
        if (! $this->isPostgres()) {
            Schema::table('affiliations', function (Blueprint $table) use ($roles) {
                $table->enum('role', $roles)->change();
            });

            return;
        }

        $checks = DB::select(<<<'SQL'
            select c.conname
            from pg_constraint c
            join pg_attribute a on a.attrelid = c.conrelid and a.attnum = any (c.conkey)
            where c.conrelid = 'affiliations'::regclass and c.contype = 'c' and cardinality(c.conkey) = 1 and a.attname = 'role'
            SQL);

        foreach ($checks as $check) {
            DB::statement("ALTER TABLE affiliations DROP CONSTRAINT \"{$check->conname}\"");
        }

        $list = implode(', ', array_map(fn (string $role): string => "'{$role}'", $roles));

        DB::statement("ALTER TABLE affiliations ADD CONSTRAINT affiliations_role_known CHECK (role IN ({$list}))");
    }

    private function isPostgres(): bool
    {
        return Schema::getConnection()->getDriverName() === 'pgsql';
    }
};
