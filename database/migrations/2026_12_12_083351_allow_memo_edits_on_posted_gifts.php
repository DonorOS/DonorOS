<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * `gifts_guard`, up to the point where a posted gift is compared with
     * its new values.
     */
    private const string GUARD_START = <<<'SQL'
        CREATE OR REPLACE FUNCTION gifts_guard() RETURNS trigger LANGUAGE plpgsql AS $$
        DECLARE
            mutable text[] := ARRAY['pledge_id', 'recurring_plan_id', 'is_anonymous', 'custom_fields', 'updated_at'];
            designated bigint;
            wrong_sign integer;
        BEGIN
            IF TG_OP = 'INSERT' THEN
                IF NEW.status <> 'draft' THEN
                    RAISE EXCEPTION 'gifts are inserted as drafts and posted by update';
                END IF;
                RETURN NEW;
            END IF;

            IF OLD.status = 'posted' THEN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'posted gift % cannot be deleted', OLD.id;
                END IF;

        SQL;

    /**
     * The statement that also lets the memo of a gift entry change.
     */
    private const string ALLOW_MEMO = <<<'SQL'
                IF OLD.entry_type = 'gift' THEN
                    mutable := mutable || 'memo'::text;
                END IF;

        SQL;

    private const string GUARD_END = <<<'SQL'
                IF to_jsonb(NEW) - mutable <> to_jsonb(OLD) - mutable THEN
                    RAISE EXCEPTION 'posted gift % is immutable; record a reversal instead', OLD.id;
                END IF;
                RETURN NEW;
            END IF;

            IF TG_OP = 'UPDATE' AND NEW.status = 'posted' THEN
                SELECT coalesce(sum(amount_cents), 0),
                       count(*) FILTER (WHERE sign(amount_cents) <> sign(NEW.amount_cents))
                  INTO designated, wrong_sign
                  FROM gift_designations
                 WHERE gift_id = NEW.id;
                IF designated <> NEW.amount_cents OR wrong_sign > 0 THEN
                    RAISE EXCEPTION 'gift % cannot be posted: designations total % but the gift amount is %',
                        NEW.id, designated, NEW.amount_cents;
                END IF;
            END IF;

            RETURN coalesce(NEW, OLD);
        END $$;
        SQL;

    /**
     * Run the migrations.
     *
     * A gift's memo is an internal note and stays editable after posting. A
     * reversal's memo is the explanation of a correction, so it stays frozen
     * with the rest of the entry.
     */
    public function up(): void
    {
        if (Schema::getConnection()->getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared(self::GUARD_START.self::ALLOW_MEMO.self::GUARD_END);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::getConnection()->getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared(self::GUARD_START.self::GUARD_END);
    }
};
