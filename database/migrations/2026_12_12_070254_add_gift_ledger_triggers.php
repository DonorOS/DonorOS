<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * These triggers back the ledger actions on PostgreSQL. A gift is inserted
     * as a draft and posted by update, the update fails unless the designations
     * total the gift amount, and a posted gift and its designations are frozen.
     *
     * `gifts_guard` compares the whole row apart from a short list of editable
     * columns, so a column added to `gifts` later is frozen unless it is added
     * to that list. The `FOR SHARE` lock makes a designation change wait for a
     * posting in progress on the same gift, and the reverse.
     */
    public function up(): void
    {
        if (Schema::getConnection()->getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION gifts_guard() RETURNS trigger LANGUAGE plpgsql AS $$
            DECLARE
                mutable constant text[] := ARRAY['pledge_id', 'recurring_plan_id', 'is_anonymous', 'custom_fields', 'updated_at'];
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

            CREATE TRIGGER gifts_guard
                BEFORE INSERT OR UPDATE OR DELETE ON gifts
                FOR EACH ROW EXECUTE FUNCTION gifts_guard();

            CREATE OR REPLACE FUNCTION gift_designations_guard() RETURNS trigger LANGUAGE plpgsql AS $$
            DECLARE
                gift_status text;
            BEGIN
                IF TG_OP <> 'INSERT' THEN
                    SELECT status INTO gift_status FROM gifts WHERE id = OLD.gift_id FOR SHARE;
                    IF gift_status = 'posted' THEN
                        RAISE EXCEPTION 'designations of posted gift % are immutable', OLD.gift_id;
                    END IF;
                END IF;
                IF TG_OP <> 'DELETE' THEN
                    SELECT status INTO gift_status FROM gifts WHERE id = NEW.gift_id FOR SHARE;
                    IF gift_status = 'posted' THEN
                        RAISE EXCEPTION 'designations of posted gift % are immutable', NEW.gift_id;
                    END IF;
                END IF;
                RETURN coalesce(NEW, OLD);
            END $$;

            CREATE TRIGGER gift_designations_guard
                BEFORE INSERT OR DELETE OR UPDATE OF gift_id, fund_id, amount_cents ON gift_designations
                FOR EACH ROW EXECUTE FUNCTION gift_designations_guard();
            SQL);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::getConnection()->getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS gift_designations_guard ON gift_designations;
            DROP FUNCTION IF EXISTS gift_designations_guard();
            DROP TRIGGER IF EXISTS gifts_guard ON gifts;
            DROP FUNCTION IF EXISTS gifts_guard();
            SQL);
    }
};
